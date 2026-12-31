<?php

namespace Goldnead\Marketing\Data;

use Carbon\CarbonImmutable;
use Goldnead\Marketing\Services\PublicIssues;

/**
 * One weekly issue as the open web sees it: no recipient, no tracking, no
 * layout. Built by {@see PublicIssues}.
 */
final class PublicIssue
{
    public function __construct(
        /** URL-safe, stable: `ausgabe-{number}-{slug of the subject}`. */
        public readonly string $slug,
        public readonly string $handle,
        public readonly int $number,
        public readonly string $title,
        /** The preheader the editor wrote, empty when there is none. */
        public readonly string $excerpt,
        public readonly CarbonImmutable $sentAt,
        /** The campaign text, cleaned of everything personal (PublicIssueHtml). */
        public readonly string $html,
    ) {}
}
