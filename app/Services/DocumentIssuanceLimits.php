<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class DocumentIssuanceLimits
{
    public const MAX_COLLECTIVE = 1000;

    public const MAX_INDIVIDUAL = 500;

    public const MAX_NAME_LENGTH = 255;

    // Leave room for CRLF separators and one extra name so the count check can report overflow.
    public const MAX_EXTERNAL_INPUT = (self::MAX_COLLECTIVE + 1) * (self::MAX_NAME_LENGTH + 2);

    /** @return array{collective:int, individual:int, chunk_size:int} */
    public function values(): array
    {
        $setting = DB::table('document_issuance_settings')->find(1);

        return [
            'collective' => (int) ($setting->collective ?? 100),
            'individual' => (int) ($setting->individual ?? 100),
            'chunk_size' => (int) ($setting->chunk_size ?? 50),
        ];
    }

    public function limit(string $mode): int
    {
        abort_unless(in_array($mode, ['collective', 'individual'], true), 422);

        return $this->values()[$mode];
    }
}
