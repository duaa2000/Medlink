<?php

namespace App\Services\Clinics;

use App\Models\ScheduleTemplate;

final class ScheduleTemplateUpdateResult
{
    public function __construct(
        public readonly ScheduleTemplate $template,
        public readonly ScheduleTemplateCascadeSummary $cascade,
    ) {}
}
