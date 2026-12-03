<?php

namespace App\Jobs;

use App\Models\School;
use App\Services\ActivityAssessmentNotices;
use App\Support\SchoolContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendActivityAssessmentNotice implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $action,
        public string $subjectType,
        public int $subjectId,
        public ?int $schoolId,
        public ?int $version,
    ) {}

    public function handle(SchoolContext $context, ActivityAssessmentNotices $notices): void
    {
        $previous = $context->school();
        $school = $this->schoolId ? School::query()->where('is_active', true)->find($this->schoolId) : null;
        if ($this->schoolId && ! $school) {
            return;
        }
        try {
            $school ? $context->set($school) : $context->clear();
            $notices->deliver($this->action, $this->subjectType, $this->subjectId, $this->schoolId, $this->version);
        } finally {
            $previous ? $context->set($previous) : $context->clear();
        }
    }
}
