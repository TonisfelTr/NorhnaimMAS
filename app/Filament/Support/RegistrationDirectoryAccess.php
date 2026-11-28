<?php

namespace App\Filament\Support;

use App\Models\User;
use Filament\Facades\Filament;
use Filament\Panel;

final class RegistrationDirectoryAccess
{
    public static function isPlatformAdmin(): bool
    {
        $panel = Filament::getCurrentPanel() ?? Filament::getPanel('admin');
        $user = Filament::auth()->user();

        return $user instanceof User && self::allows($user, $panel);
    }

    public static function allows(User $user, Panel $panel): bool
    {
        return $panel->getId() === 'admin'
            && $user->hasRole('admins')
            && $user->hasVerifiedEmail()
            && $user->canAccessPanel($panel);
    }
}
