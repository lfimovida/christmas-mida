<?php

namespace App\Console\Commands;

use App\Models\MidaChannelIdentity;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * LF-1843 — liga (ou revoga) uma conta externa a um utilizador, para o teste em DEV
 * da porta de canais da Mida. Sem ecrã nesta fatia: o perfil virá com spec e demo próprias.
 */
class MidaChannelLink extends Command
{
    protected $signature = 'mida:channel-link {email} {channel : discord|whatsapp|telegram|phone} {external_id} {--revoke : revoke the link instead}';

    protected $description = 'Link or revoke an external account (Discord/WhatsApp/Telegram, or a phone number in E.164 for the calls worker) for a user of the Mida channel doorway';

    public function handle(): int
    {
        $channel = strtolower((string) $this->argument('channel'));
        $externalId = trim((string) $this->argument('external_id'));
        if (! in_array($channel, MidaChannelIdentity::CHANNELS, true)) {
            $this->error('Unknown channel; use '.implode(', ', MidaChannelIdentity::CHANNELS).'.');

            return self::FAILURE;
        }
        if ($channel === 'phone') {
            // LF-100390 (t43 a2): the calls worker always sends E.164 («+351912345678»), so the link
            // is stored in that form whatever was typed («912 345 678», «00351…»), or refused.
            $externalId = (string) preg_replace('/[\s().-]/', '', $externalId);
            if (str_starts_with($externalId, '00')) {
                $externalId = '+'.substr($externalId, 2);
            }
            if (preg_match('/^\d{9}$/', $externalId) === 1) {
                $externalId = '+351'.$externalId;
            }
            if (preg_match('/^\+\d{8,15}$/', $externalId) !== 1) {
                $this->error('A phone number must be E.164, e.g. +351912345678.');

                return self::FAILURE;
            }
        }
        if ($externalId === '' || strlen($externalId) > 191) {
            $this->error('external_id must be 1-191 characters.');

            return self::FAILURE;
        }
        $user = User::where('email', (string) $this->argument('email'))->first();
        if (! $user) {
            $this->error('No user with that email.');

            return self::FAILURE;
        }

        $identity = MidaChannelIdentity::where('channel', $channel)->where('external_id', $externalId)->first();

        if ($this->option('revoke')) {
            if (! $identity || $identity->user_id !== $user->id) {
                $this->error('That account is not linked to this user.');

                return self::FAILURE;
            }
            $identity->forceFill(['revoked_at' => now()])->save();
            $this->info("Revoked {$channel}:{$externalId} for {$user->email}.");

            return self::SUCCESS;
        }

        if ($identity && $identity->user_id !== $user->id && $identity->revoked_at === null) {
            $this->error('That account is already linked to another user; revoke it first.');

            return self::FAILURE;
        }
        // A revoked account is re-linked (to the same or another user) by reusing its row: (channel, external_id) is unique.
        $identity ??= new MidaChannelIdentity(['channel' => $channel, 'external_id' => $externalId]);
        $identity->forceFill(['user_id' => $user->id, 'verified_at' => now(), 'revoked_at' => null])->save();
        $this->info("Linked {$channel}:{$externalId} to {$user->email}.");

        return self::SUCCESS;
    }
}
