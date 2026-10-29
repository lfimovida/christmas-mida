<?php

namespace App\Services\ProcessEmail;

use RuntimeException;

/**
 * A summary that could not be produced, with a fixed category for the log.
 *
 * The message is always EmailAiSummarizer::ERROR; the category and the HTTP
 * status are application-owned values, so the log line never carries an email
 * body, a prompt or provider output.
 */
final class EmailAiSummaryFailure extends RuntimeException
{
    public const CATEGORIES = ['provider_error', 'empty_output', 'too_long', 'tool_calls', 'finish_reason',
        'link_pattern', 'placeholder', 'unsupported_certainty', 'selection_changed', 'stale_version',
        'no_access', 'disabled', 'other'];

    public function __construct(public readonly string $category, public readonly ?int $status = null)
    {
        parent::__construct(EmailAiSummarizer::ERROR);
    }
}
