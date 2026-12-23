<?php

namespace Goldnead\Marketing\Services;

use Carbon\CarbonImmutable;
use Goldnead\Marketing\Contracts\Repositories\CampaignRepository;
use Goldnead\Marketing\Contracts\Repositories\MailingListRepository;
use Goldnead\Marketing\Data\Campaign;
use Goldnead\Marketing\Data\PublicIssue;
use Goldnead\Marketing\Support\PublicIssueHtml;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The weekly issues a site may show on the open web.
 *
 * A campaign is public when all of these hold, and each one guards against a
 * different mistake:
 *
 *  - the site switched the feature on (`marketing.issues.public_after_days`
 *    is a number): a package update never publishes anything by itself;
 *  - the campaign has been **sent**: a draft or a scheduled issue must not be
 *    readable before its own subscribers have it;
 *  - it carries an **issue number**: an announcement, a follow-up or a segment
 *    mail has none, and the site can say "weekly issue" without guessing;
 *  - it was sent at least `public_after_days` full days ago: the subscribers
 *    have it first.
 *
 * Everything outside that answers "nothing here", never "not allowed": the
 * caller turns it into a 404, and a guessable URL cannot be used to find out
 * what exists.
 *
 * The HTML is the campaign text alone, rendered with neutral variables and
 * cleaned of personal parts ({@see PublicIssueHtml}). Layout, footer,
 * unsubscribe link and tracking never get in. Title and excerpt go through the
 * same variables, so a `{{ first_name }}` in a subject is not in the page title
 * or the address either.
 *
 * One issue that cannot be rendered is left out and logged; it does not take
 * the others with it.
 */
class PublicIssues
{
    public function __construct(
        protected CampaignRepository $campaigns,
        protected MailingListRepository $lists,
        protected CampaignRenderer $renderer,
    ) {}

    /**
     * Public issues, newest first, each rendered. A list that only needs titles
     * should cache this: every call renders every issue.
     *
     * Two campaigns that would share an address (same number, same subject: a
     * correction mail) are one issue, the newer one.
     *
     * @return Collection<int, PublicIssue>
     */
    public function all(): Collection
    {
        return $this->build($this->eligible());
    }

    /** One public issue by its slug, or null (draft, too young, not an issue, unknown). */
    public function find(string $slug): ?PublicIssue
    {
        // Only the campaigns with this number are rendered to find it.
        if (preg_match('/^ausgabe-(\d+)(?:-|$)/', $slug, $match) !== 1) {
            return null;
        }

        $number = (int) $match[1];

        return $this->build($this->eligible()->filter(fn (Campaign $c): bool => $c->issueNumber === $number))
            ->first(fn (PublicIssue $issue): bool => $issue->slug === $slug);
    }

    /** @return Collection<int, Campaign> */
    protected function eligible(): Collection
    {
        $days = config('marketing.issues.public_after_days');

        // Off unless a number was set. A settings screen or an env file hands
        // it over as a string, so "3" counts; "" and anything else do not.
        if (! is_numeric($days) || (int) $days < 0) {
            return collect();
        }

        $cutoff = CarbonImmutable::now()->subDays((int) $days);

        return $this->campaigns->all()
            ->filter(fn (Campaign $campaign): bool => $campaign->issueNumber !== null
                && $campaign->status === Campaign::STATUS_SENT
                && $campaign->sentAt !== null
                && $campaign->sentAt->lessThanOrEqualTo($cutoff))
            ->sortByDesc(fn (Campaign $campaign): int => $campaign->sentAt?->getTimestamp() ?? 0)
            ->values();
    }

    /**
     * @param  Collection<int, Campaign>  $campaigns
     * @return Collection<int, PublicIssue>
     */
    protected function build(Collection $campaigns): Collection
    {
        if ($campaigns->isEmpty()) {
            return collect();
        }

        $prefixes = $this->renderer->personalLinkPrefixes();

        return $campaigns
            ->map(fn (Campaign $campaign): ?PublicIssue => $this->make($campaign, $prefixes))
            ->filter()
            ->unique(fn (PublicIssue $issue): string => $issue->slug)
            ->values();
    }

    /** @param  array<int, string>  $prefixes */
    protected function make(Campaign $campaign, array $prefixes): ?PublicIssue
    {
        $list = $campaign->listHandle ? $this->lists->find($campaign->listHandle) : null;

        // The renderer needs the list (`{{ list.name }}`). A list that was
        // deleted afterwards leaves an issue that cannot be rendered, and an
        // issue that cannot be rendered is not shown. Nor is a mail to a list
        // kept for somebody else.
        if (! $list || $list->separate) {
            return null;
        }

        try {
            $headline = $this->renderer->archiveHeadline($campaign, $list);

            $html = PublicIssueHtml::clean($this->renderer->renderContentForArchive($campaign, $list), $prefixes);
        } catch (Throwable $e) {
            Log::error('[marketing] Public issue ['.$campaign->handle.'] could not be rendered and is left out: '.$e->getMessage());

            return null;
        }

        // Whatever of a placeholder survived rendering (an escaped one, one in
        // a form the template engine does not know) is not for the open web.
        $strip = fn (string $text): string => trim((string) preg_replace('/\{\{.*?\}\}|\{%.*?%\}/s', '', $text));

        $title = $strip($headline['subject']) !== '' ? $strip($headline['subject']) : $strip($campaign->name);

        return new PublicIssue(
            slug: $this->slugFor((int) $campaign->issueNumber, $title),
            handle: $campaign->handle,
            number: (int) $campaign->issueNumber,
            title: $title,
            excerpt: $strip($headline['preheader']),
            sentAt: $campaign->sentAt,
            html: $strip($html),
        );
    }

    protected function slugFor(int $number, string $title): string
    {
        $words = Str::slug($title);

        return 'ausgabe-'.$number.($words !== '' ? '-'.$words : '');
    }
}
