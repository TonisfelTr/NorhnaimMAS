<?php

namespace App\Filament\Support;

use Illuminate\Database\Eloquent\Model;

trait PlatformReadOnlyResource
{
    public static function canViewAny(): bool
    {
        return RegistrationDirectoryAccess::isPlatformAdmin() && parent::canViewAny();
    }

    public static function canView(Model $record): bool
    {
        return RegistrationDirectoryAccess::isPlatformAdmin() && parent::canView($record);
    }

    public static function canCreate(): bool { return false; }
    public static function canEdit(Model $record): bool { return false; }
    public static function canDelete(Model $record): bool { return false; }
    public static function canDeleteAny(): bool { return false; }
    public static function canForceDelete(Model $record): bool { return false; }
    public static function canForceDeleteAny(): bool { return false; }
    public static function canRestore(Model $record): bool { return false; }
    public static function canRestoreAny(): bool { return false; }
    public static function canReplicate(Model $record): bool { return false; }
    public static function canReorder(): bool { return false; }
}
