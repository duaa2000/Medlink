<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Staff\StoreScheduleTemplateRequest;
use App\Http\Requests\Api\V1\Staff\UpdateScheduleTemplateRequest;
use App\Http\Resources\Api\V1\ScheduleTemplateResource;
use App\Http\Responses\ApiResponse;
use App\Models\ScheduleTemplate;
use App\Services\Clinics\ScheduleTemplateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ScheduleTemplateController extends Controller
{
    /**
     * The week as staff read it, independent of the ENUM's declaration order.
     *
     * @var list<string>
     */
    private const WEEK_ORDER = [
        'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday',
    ];

    public function __construct(private readonly ScheduleTemplateService $templates) {}

    public function index(Request $request): JsonResponse
    {
        $clinic = $request->user()->clinic;

        $this->authorize('viewAny', [ScheduleTemplate::class, $clinic]);

        $records = ScheduleTemplate::query()
            ->where('clinic_id', $clinic->id)
            ->get()
            ->sortBy(fn (ScheduleTemplate $t) => sprintf(
                '%d-%s',
                array_search($t->day_of_week, self::WEEK_ORDER, true),
                (string) $t->start_time,
            ))
            ->values();

        return ApiResponse::collection(ScheduleTemplateResource::collection($records));
    }

    public function store(StoreScheduleTemplateRequest $request): JsonResponse
    {
        $template = $this->templates->create($request->user()->clinic, $request->validated());

        return ApiResponse::created(
            new ScheduleTemplateResource($template),
            'تمت إضافة الدوام.',
        );
    }

    public function update(UpdateScheduleTemplateRequest $request, ScheduleTemplate $scheduleTemplate): JsonResponse
    {
        $result = $this->templates->update($scheduleTemplate, $request->validated(), $request->user());

        return ApiResponse::success(
            [
                'template' => new ScheduleTemplateResource($result->template),
                'schedule_template_cascade' => $result->cascade->toArray(),
            ],
            'تم تحديث الدوام.',
        );
    }

    /**
     * Soft delete. Sessions already generated from this template keep their own
     * snapshotted capacity, so a booked or running day is never disturbed.
     */
    public function destroy(ScheduleTemplate $scheduleTemplate): JsonResponse
    {
        $this->authorize('delete', $scheduleTemplate);

        $this->templates->delete($scheduleTemplate);

        return ApiResponse::success(null, 'تم حذف الدوام.');
    }
}
