<?php

namespace Goldnead\Marketing\Jobs;

use Carbon\CarbonImmutable;
use Goldnead\Leadhub\Contracts\Repositories\ContactRepository;
use Goldnead\Leadhub\Contracts\Repositories\SegmentRepository;
use Goldnead\Leadhub\Facades\LeadHub;
use Goldnead\Leadhub\Support\EmailNormalizer;
use Goldnead\Marketing\Contracts\Repositories\CampaignRepository;
use Goldnead\Marketing\Contracts\Repositories\MailingListRepository;
use Goldnead\Marketing\Data\Campaign;
use Goldnead\Marketing\Events\CampaignSending;
use Goldnead\Marketing\Events\CampaignSent;
use Goldnead\Marketing\Integrations\Automations\AutomationsBridge;
use Goldnead\Marketing\Models\Message;
use Goldnead\Marketing\Models\Subscription;
use Goldnead\Marketing\Sending\SingleSend;
use Goldnead\Marketing\Services\AbTest;
use Goldnead\Marketing\Services\VariantAssigner;
use Goldnead\Marketing\Support\SendSnapshot;
use Goldnead\Suppression\Contracts\Gate as SuppressionGate;
use Goldnead\Suppression\Exceptions\SuppressionCheckFailed;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Snapshots the audience of a campaign into message rows and fans out one
 * SendMessageJob per recipient, honouring the configured throttle.
 */
class StartCampaignJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * @param  bool  $winnerPass  the second pass of an A/B test: the winning
     *                            subject to everybody the test did not reach
     */
    public function __construct(public string $campaignHandle, public bool $winnerPass = false) {}

    public function handle(
        CampaignRepository $campaigns,
        ContactRepository $contacts,
        SuppressionGate $gate,
        VariantAssigner $variants,
    ): void {
        $campaign = $campaigns->find($this->campaignHandle);

        if (! $campaign || $campaign->status !== Campaign::STATUS_SENDING) {
            return;
        }

        // The last gate for a series mail: its concert must still be ahead.
        // The sync never plans one for after the doors open, but a date moved
        // forward after the approval, or a queue that ran late, can still get
        // here — and a concert invitation after the concert reaches nobody
        // who can use it. Generic for both anchors.
        $startsAt = $campaign->series !== null ? ($campaign->meta['event']['starts_at'] ?? null) : null;

        if (is_string($startsAt) && $startsAt !== '' && CarbonImmutable::parse($startsAt)->lessThanOrEqualTo(CarbonImmutable::now())) {
            Log::error(
                "Marketing did not send series campaign [{$campaign->handle}]: its concert already started "
                ."({$startsAt}). Nobody was sent anything."
            );

            return;
        }

        // A/B test with a share: two passes. The first reaches the test group
        // only, the second (after the wait) everybody else with the winner.
        // Without a share this is all one pass, as it always was.
        $ab = app(AbTest::class);
        $testing = $campaign->hasTestShare();
        $abState = $ab->state($campaign);

        if ($this->winnerPass && (! $testing || ! $ab->winnerDecided($campaign))) {
            return;
        }

        // A retried first pass after the winner went out has nothing left to do.
        if ($testing && ! $this->winnerPass && $ab->winnerDecided($campaign)) {
            return;
        }

        $testPass = $testing && ! $this->winnerPass;
        $winner = $this->winnerPass ? (string) ($abState['winner'] ?? VariantAssigner::VARIANT_A) : null;
        $testLastId = (int) ($abState['test_last_message_id'] ?? 0);

        if (! $this->winnerPass) {
            event(new CampaignSending($campaign));

            $this->recordSnapshot($campaign);
        }

        if ($testPass) {
            $ab->begin($campaigns, $campaign);
        }

        $queue = (string) config('marketing.sending.queue', 'default');
        $perMinute = (int) config('marketing.sending.messages_per_minute', 0);
        $index = 0;

        // Optional segment narrowing. The audience is ALWAYS the subscribed
        // members of the list (consent comes solely from the list); a segment
        // only intersects that set down. Resolved LIVE at send time as a set of
        // LeadHub contact UUIDs. `null` = no segment filter (whole list).
        $segmentMemberIds = $this->resolveSegmentMemberIds($campaign);

        // "One track at a time": people inside a running sequence that pauses
        // the newsletter are left out of this issue. Asked per chunk below;
        // `$sequencePaused` counts them, `$asked` records that the question
        // was put to automations at all (null answers never count).
        $sequencePaused = 0;
        $asked = false;
        // Nobody on a list kept for somebody else has a contact to ask, and our
        // sequences hold back our newsletter, not theirs.
        $separate = app(MailingListRepository::class)->find((string) $campaign->listHandle)->separate ?? false;
        $pausing = ! $separate && $this->pausesForSequences($campaign);
        // Resolved here and not injected: callers that run `handle()` by hand
        // pass the first four dependencies, and that signature stays.
        $automations = app(AutomationsBridge::class);

        try {
            Subscription::query()
                ->forList((string) $campaign->listHandle)
                ->subscribed()
                ->chunkById((int) config('marketing.sending.chunk', 200), function ($subscriptions) use ($campaign, $separate, $contacts, $gate, $variants, $automations, $pausing, $queue, $perMinute, $segmentMemberIds, $ab, $testing, $testPass, $winner, $testLastId, &$index, &$sequencePaused, &$asked) {
                    // One question per chunk rather than one per subscriber.
                    // The addresses this returns never become Message rows at
                    // all — a blocked address must not enter a send, not merely
                    // fail to leave one.
                    // A running winner pass says so, once per chunk: the resume
                    // path only re-queues a pass that has gone quiet.
                    if ($this->winnerPass) {
                        $ab->heartbeat($campaign->handle);
                    }

                    $suppressed = $gate->suppressedAmong($subscriptions->pluck('email'));

                    $inSequence = $pausing
                        ? $automations->subjectsInPausingRuns($subscriptions->map(fn ($s) => $this->subjectOf($s)))
                        : null;
                    $asked = $asked || $inSequence !== null;
                    $inSequence = $inSequence === null ? [] : array_flip($inSequence);

                    foreach ($subscriptions as $subscription) {
                        if (isset($suppressed[(string) $subscription->email_normalized])) {
                            continue;
                        }

                        if (! $separate && $this->contactOptedOut($contacts, $subscription)) {
                            continue;
                        }

                        // Segment narrows the list. A subscribed member with no
                        // linked contact, or a contact outside the segment, is
                        // excluded — but consent is never granted by the segment.
                        if ($segmentMemberIds !== null
                            && ! isset($segmentMemberIds[(string) $subscription->contact_uuid])) {
                            continue;
                        }

                        // A/B test: the first pass reaches the test group only; the
                        // winner pass everybody else. Before the sequence count on
                        // purpose, so nobody is counted in the pass that skips them.
                        if ($testing) {
                            $inTestGroup = $ab->inTestGroup(
                                $campaign->handle,
                                (string) $subscription->uuid,
                                $subscription->brand_id === null ? null : (int) $subscription->brand_id,
                                $campaign->abShare,
                            );

                            if ($testPass && ! $inTestGroup) {
                                continue;
                            }

                            // Somebody the test already mailed. Only a row from the
                            // test itself counts (id up to the last one it wrote): a
                            // test-group member who subscribed during the wait has
                            // none and gets the winner like the rest.
                            if (! $testPass && $inTestGroup && Message::forCampaign($campaign->handle)
                                ->where('subscription_id', $subscription->id)
                                ->where('id', '<=', $testLastId)
                                ->exists()) {
                                continue;
                            }
                        }

                        // Counted only here, after every other reason to skip
                        // somebody: "left out because of a sequence" must mean
                        // people who would otherwise have got this issue.
                        if (isset($inSequence[$this->subjectOf($subscription)])) {
                            $sequencePaused++;

                            continue;
                        }

                        // Idempotent: a retried job never double-creates messages.
                        //
                        // The variant is decided HERE, at the snapshot, and
                        // written onto the row — not at render time and not at
                        // send time. Two things keep it from ever moving:
                        // firstOrCreate leaves an existing row's attributes
                        // alone, so a second pass reads the stored variant
                        // rather than writing one; and VariantAssigner is a
                        // pure function of (brand, campaign, subscription
                        // uuid), so even a row that was deleted and rebuilt
                        // comes back in the same bucket.
                        $message = Message::query()->firstOrCreate(
                            [
                                'campaign_handle' => $campaign->handle,
                                'subscription_id' => $subscription->id,
                            ],
                            [
                                'email' => $subscription->email,
                                'status' => Message::STATUS_PENDING,
                                'variant' => $winner ?? $this->variantFor($campaign, $subscription, $variants),
                            ],
                        );

                        if ($message->status !== Message::STATUS_PENDING) {
                            continue;
                        }

                        $job = SendMessageJob::dispatch($message->id)->onQueue($queue);

                        if ($perMinute > 0) {
                            $job->delay(now()->addMinutes(intdiv($index, $perMinute)));
                        }

                        $index++;
                    }
                });
        } catch (SuppressionCheckFailed $e) {
            // The gate could not answer, so the campaign stops.
            //
            // Note the deliberate contrast with resolveSegmentMemberIds() a few
            // lines up, which fails OPEN: a segment it cannot resolve is ignored
            // and the campaign goes to the whole list. That is correct there and
            // wrong here, and the difference is not a style inconsistency. A
            // segment *narrows* an audience — it never grants consent, so losing
            // it can only send to more people who already said yes. Suppression
            // is the opposite kind of check: it is the only thing standing
            // between the send and an address that said no, so losing it must
            // stop everything.
            //
            // Anyone tempted to make these two behave alike should read that
            // paragraph before touching either.
            $campaign->status = Campaign::STATUS_DRAFT;
            $campaigns->save($campaign);

            Log::error(
                "Marketing aborted campaign [{$campaign->handle}] before sending: the suppression gate "
                .'could not be queried, so it is not known which recipients are blocked. The campaign was '
                .'returned to draft rather than sent to everyone. Reason: '.$e->getMessage()
            );

            throw $e;
        }

        if ($asked) {
            $this->recordSequencePause($campaigns, $campaign, $sequencePaused);
        }

        if ($this->winnerPass) {
            $ab->winnerPassDone($campaigns, $campaign);
        }

        // The test pass ends here; the campaign stays `sending` until the
        // winner went out. Nothing to finalise.
        if ($testPass) {
            $ab->snapshotDone($campaigns, $campaign);

            return;
        }

        // Empty audience: nothing will ever finalize the campaign, so do it here.
        //
        // The winner pass finalises here too, whatever it queued: while it ran,
        // SendMessageJob held the campaign open (a fast worker must not close
        // it before the later chunks exist), so when every message is already
        // resolved by now this is the only place left to close it. On the
        // campaign as stored now, not the copy this job started with, which
        // lacks the flag the pass just wrote.
        if (($index === 0 || $this->winnerPass) && Message::forCampaign($campaign->handle)->pending()->count() === 0) {
            $campaign = $campaigns->find($campaign->handle) ?? $campaign;

            if ($campaign->status !== Campaign::STATUS_SENDING) {
                return;
            }

            $campaign->status = Campaign::STATUS_SENT;
            $campaign->sentAt = CarbonImmutable::now();
            $campaigns->save($campaign);

            // Automations and webhooks wait for it, and they are ours.
            if (! $separate) {
                event(new CampaignSent($campaign));
            }
        }
    }

    /**
     * Does this send leave out people who are inside a running sequence?
     *
     * Only a newsletter does (class `marketing`: the capped one), and only
     * unless the editor ticked "send anyway" on the campaign. Reminders,
     * digests and receipts go to people for a reason that does not wait for
     * their welcome series to end.
     */
    protected function pausesForSequences(Campaign $campaign): bool
    {
        return ! $campaign->sendsDuringSequences() && $campaign->mailClass()->countsTowardCap();
    }

    /** The form automations stores a person in: trimmed and lower-cased. */
    protected function subjectOf(Subscription $subscription): string
    {
        return mb_strtolower(trim((string) $subscription->email));
    }

    /**
     * Keep the count on the campaign (the report shows it) and say it in the
     * log. Skipped people get no catch-up: the next issue reaches them once
     * they are out of the sequence.
     *
     * Written onto a freshly loaded campaign, not the one this job started
     * with: a queue that already ran (a sync queue, a tiny audience) may have
     * finalised the campaign meanwhile, and saving the stale copy would put
     * its status back to "sending".
     */
    protected function recordSequencePause(CampaignRepository $campaigns, Campaign $campaign, int $skipped): void
    {
        $fresh = $campaigns->find($campaign->handle) ?? $campaign;
        $meta = $fresh->meta;
        // The winner pass adds to what the test pass left out.
        $before = $this->winnerPass ? (int) ($meta['sequence_pause']['skipped'] ?? 0) : 0;
        $meta['sequence_pause'] = ['skipped' => $before + $skipped];
        $fresh->meta = $meta;
        $campaigns->save($fresh);

        Log::info(
            "Marketing campaign [{$campaign->handle}] left out {$skipped} recipient(s) who are inside "
            .'a running sequence that pauses the newsletter.'
        );
    }

    /**
     * Einmal je Versand festhalten, was rausgeht.
     *
     * Hier und nirgends sonst. Das ist die eine Stelle, an der die Vorlage
     * feststeht und der Versand beginnt: davor steht der Entwurf, danach faechert
     * sich alles in eine Zeile je Empfaenger auf. In `SendMessageJob` waere es
     * ein Schnappschuss je Empfaenger, im `CampaignRenderer` einer je
     * Rendervorgang — beides genau die Bauart, die diese Schicht vermeidet.
     *
     * Uebergeben wird die Vorlage mit ihren Platzhaltern, nie die gerenderte
     * Mail eines Empfaengers. Die Schicht weist gerenderten Inhalt zwar ab, aber
     * eine Abweisung heisst: kein Schnappschuss, und das faellt erst auf der
     * Detailseite auf. Siehe {@see CampaignRenderer::templateAtSendTime()}.
     *
     * Der Einzelversand aus einer Automation geht nicht hier durch, sondern
     * durch {@see SingleSend}, und haelt dort seinen
     * eigenen Schnappschuss fest. Beide reichen dieselbe Vorlage derselben
     * Kampagne ein, also fasst der Inhalts-Hash sie zu einer Zeile zusammen.
     */
    protected function recordSnapshot(Campaign $campaign): void
    {
        SendSnapshot::recordCampaign($campaign);
    }

    /**
     * The A/B variant this recipient belongs to, or null when the campaign is
     * not a split test.
     *
     * Keyed on `Subscription.uuid` rather than the email address or the row id.
     * The address is not the recipient's identity here — it can be corrected in
     * place, and rebucketing somebody mid-test because they fixed a typo would
     * corrupt the very thing the test measures. The auto-increment id is worse:
     * it is not preserved by a restore, and it is not brand-scoped.
     *
     * The brand comes from the subscription, which is the same brand the
     * message row is about to be stamped with, so the seed and the row can
     * never disagree about which tenant this is.
     */
    protected function variantFor(Campaign $campaign, Subscription $subscription, VariantAssigner $variants): ?string
    {
        if (! $campaign->hasVariants()) {
            return null;
        }

        return $variants->assign(
            $campaign->handle,
            (string) $subscription->uuid,
            $subscription->brand_id === null ? null : (int) $subscription->brand_id,
        );
    }

    /**
     * Resolve a campaign's segment to a lookup set of contact UUIDs, or null
     * when no segment is configured (send to the whole list).
     *
     * Fail-safe + backward-compatible: if the installed LeadHub predates
     * segments (no `segmentMemberIds` on the facade root), the segment filter
     * is silently ignored — the campaign sends to the whole list, and a single
     * warning is logged. An empty segment yields an empty set (nobody), which
     * is the correct, explicit outcome of a segment that matches no one.
     *
     * One campaign kind opts out of that mercy: a child of the concert-mail
     * series (`series` set) was BUILT around its segment — the 50 km circle
     * around the venue is the entire reason the mail exists. For it, a
     * segment that cannot be resolved is an error and sends to nobody,
     * because "the whole list" would mean a city's concert mail in every
     * mailbox of the brand. Fail-closed there, fail-open everywhere else, and
     * the difference is what the segment means to the campaign, not a style
     * choice.
     *
     * @return array<string,true>|null
     */
    protected function resolveSegmentMemberIds(Campaign $campaign): ?array
    {
        $handle = $campaign->segmentHandle;

        if (! $handle) {
            // A series child without a segment is a broken child, not a
            // "whole list" campaign: the mail was built around the circle.
            if ($campaign->series !== null) {
                Log::error(
                    "Marketing campaign [{$campaign->handle}] belongs to a series but has no segment "
                    .'handle; sending to nobody rather than to the whole list.'
                );

                return [];
            }

            return null;
        }

        if ($campaign->series !== null) {
            $segment = app(SegmentRepository::class)->findByHandle($handle);

            if ($segment === null || ! (bool) $segment->getAttribute('is_active')) {
                Log::error(
                    "Marketing campaign [{$campaign->handle}] belongs to a series but its segment "
                    ."[{$handle}] is gone or inactive; sending to nobody rather than to the whole list."
                );

                return [];
            }
        }

        // Facades proxy via __callStatic, so method_exists must target the
        // resolved root object, not the facade class.
        $root = LeadHub::getFacadeRoot();

        if (! $root || ! method_exists($root, 'segmentMemberIds')) {
            if ($campaign->series !== null) {
                Log::error(
                    "Marketing campaign [{$campaign->handle}] belongs to a series, which sends by "
                    .'segment only, but the installed LeadHub does not support segments; sending to nobody.'
                );

                return [];
            }

            Log::warning(
                "Marketing campaign [{$campaign->handle}] references segment [{$handle}] but the "
                .'installed LeadHub does not support segments; sending to the whole list instead.'
            );

            return null;
        }

        $ids = (array) LeadHub::segmentMemberIds($handle);

        // Flip to a hash set keyed by uuid for O(1) membership checks.
        return array_fill_keys(array_map('strval', $ids), true);
    }

    /**
     * Is this recipient barred from receiving the campaign?
     *
     * LeadHub's `do_not_contact` is the opt-out source of record, so this check
     * fails CLOSED: it returns true whenever the answer cannot be established.
     *
     * The contact link (`Subscription.contact_uuid`) is only a shortcut, never
     * the identity itself — for email sending the address is the identity. So we
     * resolve by uuid first and fall back to the normalized email (the same
     * fallback SubscriptionService::syncContactOnUnsubscribe() already uses). A
     * missing or stale link therefore no longer exempts anyone from the check.
     *
     * If neither lookup resolves a contact, we do not send. Every path that
     * confirms a subscription (SubscriptionService::markSubscribed() →
     * syncContactOnSubscribe() → LeadHub::ingest()) creates or resolves a
     * contact for the address, so "no contact at all" means the CRM sync failed
     * or the contact was deleted — neither of which may be read as consent.
     */
    protected function contactOptedOut(ContactRepository $contacts, Subscription $subscription): bool
    {
        $contact = $subscription->contact_uuid
            ? $contacts->findByUuid((string) $subscription->contact_uuid)
            : null;

        if (! $contact) {
            $emailNormalized = (string) ($subscription->email_normalized
                ?: EmailNormalizer::normalize((string) $subscription->email));

            $contact = $emailNormalized !== ''
                ? $contacts->findByEmailNormalized($emailNormalized)
                : null;
        }

        if (! $contact) {
            Log::warning(
                'Marketing skipped subscription ['.$subscription->uuid.'] on list ['
                .$subscription->list_handle.']: no LeadHub contact resolvable by uuid or email, '
                .'so the opt-out state cannot be verified (fail-closed).'
            );

            return true;
        }

        return (bool) ($contact->do_not_contact ?? false);
    }
}
