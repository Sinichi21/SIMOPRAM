<?php

namespace App\Services;

use App\Models\ReportVerification;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DocumentRecipientCode
{
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public function prepare(ReportVerification $version): void
    {
        DB::transaction(function () use ($version): void {
            $root = ReportVerification::query()->where('school_id', $version->school_id)
                ->lockForUpdate()->findOrFail($version->revision_root_id ?? $version->id);
            if ($root->isRevoked()) {
                return;
            }
            $known = DB::table('document_print_credentials')->where('report_verification_id', $root->id)
                ->pluck('recipient_identity')->all();
            foreach (array_diff($this->identities($version), $known) as $identity) {
                $this->generate($root->id, $identity);
            }
        }, 3);
    }

    public function codes(ReportVerification $version): array
    {
        return DB::table('document_print_credentials')->where('report_verification_id', $version->revision_root_id ?? $version->id)
            ->whereNull('revoked_at')->whereIn('recipient_identity', $this->identities($version))->pluck('encrypted_code', 'recipient_identity')
            ->map(fn (string $code) => Crypt::decryptString($code))->all();
    }

    public function resolve(ReportVerification $version, string $input): ?string
    {
        $code = strtoupper(preg_replace('/[\s-]+/', '', trim($input)));
        if (strlen($code) !== 12 || strspn($code, self::ALPHABET) !== 12) {
            return null;
        }
        $root = $version->revision_root_id ?? $version->id;

        return DB::table('document_print_credentials')->where('report_verification_id', $root)
            ->where('lookup_digest', $this->digest($root, $code))->whereNull('revoked_at')->value('recipient_identity');
    }

    public function change(ReportVerification $version, string $identity, bool $rotate): bool
    {
        return DB::transaction(function () use ($version, $identity, $rotate): bool {
            $root = ReportVerification::query()->where('school_id', $version->school_id)
                ->lockForUpdate()->findOrFail($version->revision_root_id ?? $version->id);
            abort_if($root->isRevoked(), 409);
            abort_unless(in_array($identity, $this->identities($version), true), 404);
            $updated = DB::table('document_print_credentials')->where('report_verification_id', $root->id)
                ->where('recipient_identity', $identity)->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'updated_at' => now()]);
            if ($rotate) {
                $this->generate($root->id, $identity);
            }

            return $rotate || $updated > 0;
        }, 3);
    }

    private function identities(ReportVerification $version): array
    {
        return collect($version->metadata['recipients'] ?? [])->filter(fn (array $recipient) => isset($recipient['identity_type'], $recipient['identity_id']))
            ->map(fn (array $recipient) => $recipient['identity_type'].':'.$recipient['identity_id'])->unique()->all();
    }

    private function generate(int $root, string $identity): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $code = '';
            foreach (str_split(random_bytes(12)) as $byte) {
                $code .= self::ALPHABET[ord($byte) & 31];
            }
            $inserted = DB::table('document_print_credentials')->insertOrIgnore([
                'report_verification_id' => $root, 'recipient_identity' => $identity,
                'lookup_digest' => $this->digest($root, $code),
                'encrypted_code' => Crypt::encryptString(implode('-', str_split($code, 4))),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($inserted === 1) {
                return;
            }
        }

        throw new RuntimeException('Kode verifikasi penerima tidak dapat diterbitkan.');
    }

    private function digest(int $root, string $code): string
    {
        return hash_hmac('sha256', $root.':'.$code, config('app.key'));
    }
}
