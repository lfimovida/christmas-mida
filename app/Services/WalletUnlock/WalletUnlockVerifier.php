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

    public function verifyWalletUnlock(User $user, $month, $year)
    {
        $role = $user->getRoleNames()->first();

        if (!isset($this->walletUnlockClasses[$role])) {
            throw new InvalidArgumentException("No wallet unlock verifier found for role: " . $role);
        }

        $walletUnlockVerifier = new $this->walletUnlockClasses[$role]($user, $month, $year);

        if (!$walletUnlockVerifier instanceof WalletUnlockInterface) {
            throw new InvalidArgumentException("The class must implement WalletUnlockInterface");
        }

        return $walletUnlockVerifier->verify();
    }
}
