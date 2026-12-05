<?php

namespace App\Support;

use Closure;

final class AutosaveChanges
{
    public static function scope(string $module, int|string $formId): string
    {
        return implode(':', [auth()->id(), app(SchoolContext::class)->id(), $module, $formId]);
    }

    /**
     * @param  array<string, array{base: mixed, value: mixed}>  $changes
     * @param  array<string, mixed>  $current
     * @param  array<string, string|list<string|Closure>>  $rules
     * @return array{values: array, conflicts: array}
     */
    public static function compare(array $changes, array $current, array $rules): array
    {
        validator(['changes' => $changes], [
            'changes' => 'required|array|max:100',
            'changes.*' => 'required|array:base,value',
            'changes.*.base' => 'present',
            'changes.*.value' => 'present',
        ])->validate();

        $values = $conflicts = [];

        foreach ($changes as $field => $change) {
            abort_unless(isset($rules[$field]), 422, 'Kolom nilai tidak dapat diedit.');
            $rulesForField = is_array($rules[$field]) ? $rules[$field] : explode('|', $rules[$field]);
            $attribute = __('validation.attributes.'.$field);
            $value = validator(['value' => $change['value']], ['value' => $rulesForField], [],
                ['value' => $attribute === 'validation.attributes.'.$field ? 'isian' : $attribute])->validate()['value'];
            $isText = in_array('string', $rulesForField, true);
            $value = $isText ? trim((string) $value) : ($value === null ? null : round((float) $value, 2));
            $server = $current[$field] ?? ($isText ? '' : null);

            if ($value === $server) {
                continue;
            }

            $baseMatches = $change['base'] === $server || (! $isText && is_numeric($server)
                && is_numeric($change['base']) && (float) $change['base'] === (float) $server);
            if (! $baseMatches) {
                $conflicts[$field] = $server;

                continue;
            }

            $values[$field] = $value;
        }

        return compact('values', 'conflicts');
    }
}
