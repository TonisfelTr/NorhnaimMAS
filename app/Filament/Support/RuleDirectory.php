<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Filament\Resources\RuleResource;
use App\Models\Rule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Server-side writes; do not trust visibility of Filament buttons or form state. */
final class RuleDirectory
{
    public static function create(array $data): Rule
    {
        abort_unless(RuleResource::canCreate(), 403);
        return Rule::query()->create(self::validated($data));
    }

    public static function update(Rule $record, array $data): Rule
    {
        abort_unless(RuleResource::canViewAny(), 403);

        return DB::transaction(function () use ($record, $data): Rule {
            // Serialize with reference creation via the foreign key's row lock.
            $locked = Rule::query()->lockForUpdate()->findOrFail($record->getKey());
            abort_unless(RuleResource::canEdit($locked), 403);
            $locked->fill(self::validated($data));
            $locked->saveOrFail();
            return $locked;
        });
    }

    public static function delete(Rule $record): void
    {
        abort_unless(RuleResource::canViewAny(), 403);

        DB::transaction(function () use ($record): void {
            $locked = Rule::query()->lockForUpdate()->findOrFail($record->getKey());
            abort_unless(RuleResource::canDelete($locked), 403);
            if ($locked->delete() !== true) {
                throw new \RuntimeException('Reason deletion failed');
            }
        });
    }

    private static function validated(array $data): array
    {
        $payload = [];
        foreach (['point', 'text'] as $key) {
            $value = $data[$key] ?? null;
            $payload[$key] = is_string($value) ? trim($value) : $value;
        }

        return Validator::make(['data' => $payload], [
            'data.point' => ['required', 'string', 'max:255'],
            'data.text' => ['required', 'string', 'max:4000'],
        ], [], [
            'data.point' => 'пункт правил',
            'data.text' => 'причина блокировки',
        ])->validate()['data'];
    }
}
