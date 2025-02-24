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

    public function verifyWalletUnlock(User $user, Carbon $date = null)
    {
        $currentDate = $date ?? Carbon::now();

        $role = $user->getRoleNames()->first();

        if (!isset($this->walletUnlockClasses[$role])) {
            throw new InvalidArgumentException("No wallet unlock verifier found for role: " . $role);
        }

        $walletUnlockVerifier = new $this->walletUnlockClasses[$role]($user, $currentDate);

        if (!$walletUnlockVerifier instanceof WalletUnlockInterface) {
            throw new InvalidArgumentException("The class must implement WalletUnlockInterface");
        }

        return $walletUnlockVerifier->verify();
    }
}
