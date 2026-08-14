<?php

namespace App\Http\Controllers\Api\Patient;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Patient\RequestOtpRequest;
use App\Http\Requests\Api\Patient\VerifyOtpRequest;
use App\Models\Patient;
use App\Services\Auth\OtpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(private readonly OtpService $otpService) {}

    public function requestOtp(RequestOtpRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $patient = Patient::where('phone', $validated['phone'])->first();

        if ($patient && $patient->isVerified()) {
            // مريض موجود ومُتحقق منه → دخول عادي، بنتجاهل full_name لو اتبعت
        } elseif ($patient && ! $patient->isVerified()) {
            // محاولة تسجيل سابقة لم تكتمل → نحدّث الاسم ونعيد المحاولة
            $patient->update(['full_name' => $validated['full_name']]);
        } else {
            // رقم جديد تمامًا
            $patient = Patient::create([
                'phone' => $validated['phone'],
                'full_name' => $validated['full_name'],
                'phone_verified_at' => null,
            ]);
        }

        $code = $this->otpService->generate($patient);

        return response()->json([
            'message' => 'تم إرسال رمز التحقق.',
            'is_new_registration' => ! $patient->isVerified(),
            // TODO(V1): إزالة هذا الحقل عند تفعيل خدمة SMS الفعلية
            'debug_otp' => app()->environment('local', 'testing') ? $code : null,
        ]);
    }

    public function verifyOtp(VerifyOtpRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $patient = Patient::where('phone', $validated['phone'])->first();

        if (! $patient) {
            throw ValidationException::withMessages([
                'phone' => 'لا يوجد طلب فعّال لهذا الرقم. الرجاء البدء من جديد.',
            ]);
        }

        $this->otpService->verify($patient, $validated['code']);

        if (! $patient->isVerified()) {
            $patient->update(['phone_verified_at' => now()]);
        }

        $token = $patient->createToken('patient-app')->plainTextToken;

        return response()->json([
            'message' => 'تم التحقق بنجاح.',
            'token' => $token,
            'patient' => $patient,
        ]);
    }
}