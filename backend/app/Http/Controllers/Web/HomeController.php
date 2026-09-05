<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\Discovery\DoctorDirectoryService;
use Illuminate\View\View;

class HomeController extends Controller
{
    /**
     * The design lays the doctors section out as a six-card grid. More than six
     * qualifying doctors are grouped into further pages the visitor steps
     * through in place, so nobody is permanently hidden.
     */
    private const DOCTORS_PER_PAGE = 6;

    public function __construct(private readonly DoctorDirectoryService $doctorDirectory) {}

    public function index(): View
    {
        $doctors = $this->doctorDirectory->publicDirectory();

        return view('home.index', [
            'doctorPages' => array_chunk($doctors, self::DOCTORS_PER_PAGE),
        ]);
    }
}
