<?php

namespace Goldnead\Marketing\Services;

use Carbon\CarbonImmutable;
use Goldnead\Marketing\Contracts\Repositories\CampaignRepository;
use Goldnead\Marketing\Contracts\Repositories\MailingListRepository;
use Goldnead\Marketing\Data\Campaign;
use Goldnead\Marketing\Data\PublicIssue;
use Goldnead\Marketing\Support\PublicIssueHtml;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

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
 * unsubscribe link and tracking never get in.
 */
class PublicIssues
{
    public function __construct(
        protected CampaignRepository $campaigns,
        protected MailingListRepository $lists,
        protected CampaignRenderer $renderer,
    ) {}

    /**
     * Public issues, newest first, rendered. For the one page that shows an
     * issue use {@see find()}, which renders one; this renders them all, so a
     * list view should use {@see summaries()}.
     *
     * @return Collection<int, PublicIssue>
     */
    public function all(): Collection
    {
        return $this->eligible()
            ->map(fn (Campaign $campaign): ?PublicIssue => $this->build($campaign))
            ->filter()
            ->values();
    }

    /**
     * The same set without the HTML, cheap enough for an index page: the text
     * of every issue is not rendered to show a title and a date.
     *
     * @return Collection<int, PublicIssue>
     */
    public function summaries(): Collection
    {
        return $this->eligible()
            ->map(fn (Campaign $campaign): PublicIssue => $this->make($campaign, ''))
            ->values();
    }

    /** One public issue by its slug, or null (draft, too young, not an issue, unknown). */
    public function find(string $slug): ?PublicIssue
    {
        $campaign = $this->eligible()->first(fn (Campaign $c): bool => $this->slugFor($c) === $slug);

        return $campaign ? $this->build($campaign) : null;
    }

    public function slugFor(Campaign $campaign): string
    {
        $words = Str::slug($campaign->subject !== '' ? $campaign->subject : $campaign->name);

        return 'ausgabe-'.$campaign->issueNumber.($words !== '' ? '-'.$words : '');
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

    protected function build(Campaign $campaign): ?PublicIssue
    {
        $list = $campaign->listHandle ? $this->lists->find($campaign->listHandle) : null;

        // The renderer needs the list (`{{ list.name }}`). A list that was
        // deleted afterwards leaves an issue that cannot be rendered, and an
        // issue that cannot be rendered is not shown.
        if (! $list) {
            return null;
        }

        return $this->make($campaign, PublicIssueHtml::clean($this->renderer->renderContentForArchive($campaign, $list)));
    }

    protected function make(Campaign $campaign, string $html): PublicIssue
    {
        return new PublicIssue(
            slug: $this->slugFor($campaign),
            handle: $campaign->handle,
            number: (int) $campaign->issueNumber,
            title: $campaign->subject !== '' ? $campaign->subject : $campaign->name,
            excerpt: trim((string) $campaign->preheader),
            sentAt: $campaign->sentAt,
            html: $html,
        );
    }
}
