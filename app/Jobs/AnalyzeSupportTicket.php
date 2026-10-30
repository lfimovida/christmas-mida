<?php

namespace App\Jobs;

use App\Services\Tickets\MidaAutomaticTicketSupport;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class AnalyzeSupportTicket implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 240;

    public int $backoff = 10;

    public function __construct(public int $ticketId, public string $fingerprint, public bool $failureOnly = false) {}

    public function handle(MidaAutomaticTicketSupport $support): void
    {
        try {
            if ($support->process($this->ticketId, $this->fingerprint, $this->failureOnly) === 'busy') {
                $this->release(10);
            }
        } catch (Throwable $exception) {
            Log::warning('MIDA ticket processing failed', ['ticket_id' => $this->ticketId, 'type' => get_class($exception)]);
            // failed_jobs must not retain provider content, SQL bindings or ticket text.
            throw new RuntimeException('MIDA support processing unavailable.');
        }
    }

    public function failed(?Throwable $exception): void
    {
        try {
            if (app(MidaAutomaticTicketSupport::class)->process($this->ticketId, $this->fingerprint, true) === 'busy'
                && ! $this->failureOnly) {
                self::dispatch($this->ticketId, $this->fingerprint, true)->onConnection('mida_tickets')
                    ->onQueue('mida-tickets')->delay(610)->afterCommit();
            }
        } catch (Throwable $failure) {
            Log::warning('MIDA ticket final handoff unavailable', ['ticket_id' => $this->ticketId, 'type' => get_class($failure)]);
        }
    }
}
