<?php

namespace App\Services\WalletUnlock;

use App\Models\User;
use Carbon\Carbon;
use InvalidArgumentException;

class WalletUnlockVerifier
{
    protected array $walletUnlockClasses = [
        'Consultant' => ConsultantWalletUnlock::class,
        'TeamDirector' => TeamDirectorWalletUnlock::class,
    ];

    public static function supportsRole(string $role): bool
    {
        return in_array($role, ['Consultant', 'TeamDirector']);
    }

    public function verifyWalletUnlock(User $user, $month, $year)
    {
        $role = $user->getRoleNames()->first();

        if (!isset($this->walletUnlockClasses[$role])) {
            return null;
        }

        $walletUnlockVerifier = new $this->walletUnlockClasses[$role]($user, $month, $year);

        if (!$walletUnlockVerifier instanceof WalletUnlockInterface) {
            return null;
        }

        return $walletUnlockVerifier->verify();
    }
}
