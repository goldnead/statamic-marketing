<?php

use Goldnead\BrandContext\Map\MapPeriod;
use Goldnead\BrandContext\Sending\SenderIdentity;
use Goldnead\Leadhub\Models\Contact;
use Goldnead\Leadhub\Models\Event;
use Goldnead\Marketing\Contracts\FrequencyCap;
use Goldnead\Marketing\Contracts\MailClass;
use Goldnead\Marketing\Contracts\Repositories\CampaignRepository;
use Goldnead\Marketing\Contracts\Repositories\MailingListRepository;
use Goldnead\Marketing\Contracts\SenderIdentityResolver;
use Goldnead\Marketing\Data\Campaign;
use Goldnead\Marketing\Data\ListPreference;
use Goldnead\Marketing\Data\MailingList;
use Goldnead\Marketing\Data\PreferenceCenter;
use Goldnead\Marketing\Events\CampaignSent;
use Goldnead\Marketing\Events\MarketingSubscribed;
use Goldnead\Marketing\Events\MarketingUnsubscribed;
use Goldnead\Marketing\Events\SubscriptionPending;
use Goldnead\Marketing\Integrations\Leadhub\ContactSubscriptionsPanel;
use Goldnead\Marketing\Integrations\Map\NewsletterMapObjects;
use Goldnead\Marketing\Mail\CampaignMail;
use Goldnead\Marketing\Mail\ConfirmSubscriptionMail;
use Goldnead\Marketing\Models\MailLogEntry;
use Goldnead\Marketing\Models\Message;
use Goldnead\Marketing\Models\Subscription;
use Goldnead\Marketing\Sending\SingleSend;
use Goldnead\Marketing\Services\CampaignRenderer;
use Goldnead\Marketing\Services\CampaignReport;
use Goldnead\Marketing\Services\CampaignSender;
use Goldnead\Marketing\Services\EspEventProcessor;
use Goldnead\Marketing\Services\PublicIssues;
use Goldnead\Marketing\Services\SubscriptionPreferences;
use Goldnead\Marketing\Services\SubscriptionService;
use Goldnead\Marketing\Support\TagLinks;
use Goldnead\Suppression\Reasons;
use Goldnead\Suppression\SuppressionService;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Facades\Mail;
use Statamic\Facades\User;

/**
 * A list this installation keeps for somebody else: a platform whose customers send their own newsletters.
 *
 * Its subscribers are the customer's people. They never become contacts of the platform, the platform's own subscribers
 * never see the list, and an opt-out on one side says nothing about the other.
 */
beforeEach(function (): void {
    Mail::fake();

    $lists = app(MailingListRepository::class);
    $lists->save(new MailingList(handle: 'own', name: 'Our newsletter', doubleOptIn: false));
    $lists->save(new MailingList(handle: 'choir_7', name: 'Klangwerk', doubleOptIn: false, separate: true, fromName: 'Klangwerk e. V.'));

    $this->own = $lists->find('own');
    $this->choir = $lists->find('choir_7');
    $this->service = app(SubscriptionService::class);

    app(CampaignRepository::class)->save(new Campaign(
        handle: 'choir-mail',
        name: 'Choir mail',
        subject: 'Our concert',
        listHandle: 'choir_7',
        content: '<p>Come and listen.</p><p><a href="{{ unsubscribe_url }}">Unsubscribe</a></p>',
    ));
    $this->campaign = app(CampaignRepository::class)->find('choir-mail');
});

it('keeps both settings through the repository, in each driver', function (string $driver): void {
    config(['marketing.storage.driver' => $driver]);
    $lists = app(MailingListRepository::class);
    $lists->save(new MailingList(handle: 'choir_8', name: 'Ahornklang', separate: true, fromName: 'Ahornklang'));
    $lists->save(new MailingList(handle: 'plain', name: 'Plain'));

    expect($lists->find('choir_8')->separate)->toBeTrue()
        ->and($lists->find('choir_8')->fromName)->toBe('Ahornklang')
        ->and($lists->find('plain')->separate)->toBeFalse()
        ->and($lists->find('plain')->fromName)->toBeNull();
})->with(['flat', 'eloquent']);

it('makes no contact out of a subscriber, on the way in and on the way out', function (): void {
    $subscription = $this->service->subscribe($this->choir, 'fan@example.test');
    $this->service->unsubscribe($subscription);

    expect($subscription->fresh()->status)->toBe(Subscription::STATUS_UNSUBSCRIBED)
        ->and($subscription->fresh()->contact_uuid)->toBeNull()
        ->and(Contact::query()->count())->toBe(0);
});

it('writes nothing on a contact the installation already has under that address', function (): void {
    $this->service->subscribe($this->own, 'fan@example.test');
    $before = Event::query()->count();

    $subscription = $this->service->subscribe($this->choir, 'fan@example.test');
    app(CampaignSender::class)->queue($this->campaign);
    config(['marketing.unsubscribe.global_opt_out' => true]);
    $this->service->unsubscribe($subscription);

    expect(Event::query()->count())->toBe($before)
        ->and((bool) Contact::query()->sole()->do_not_contact)->toBeFalse();
});

it('keeps the tag of a tag link on the subscription, not on a contact', function (): void {
    $subscription = $this->service->subscribe($this->choir, 'fan@example.test');

    app(TagLinks::class)->apply($subscription, ['alto']);

    expect($subscription->fresh()->meta['tags'])->toBe(['alto'])
        ->and(Contact::query()->count())->toBe(0);
});

it('writes in the name of whoever the list belongs to, also where the brand has a sender of its own, and without our postal line', function (): void {
    config(['marketing.footer.postal_line' => 'Platform GmbH, Hauptstr. 1']);
    app()->instance(SenderIdentityResolver::class, new class implements SenderIdentityResolver
    {
        public function resolve(?int $brandId): SenderIdentity
        {
            return SenderIdentity::of(null, 'post@example.test', 'Platform');
        }
    });
    app(CampaignRepository::class)->save(new Campaign(handle: 'own-mail', name: 'Own', subject: 'News', listHandle: 'own', content: '<p>News.</p>'));
    $this->service->subscribe($this->choir, 'fan@example.test');
    $this->service->subscribe($this->own, 'reader@example.test');

    app(CampaignSender::class)->queue($this->campaign);
    app(CampaignSender::class)->queue(app(CampaignRepository::class)->find('own-mail'));

    Mail::assertSent(CampaignMail::class, fn (CampaignMail $mail) => $mail->hasTo('fan@example.test')
        && $mail->build()->hasFrom('post@example.test', 'Klangwerk e. V.') && ! str_contains($mail->rendered->html, 'Hauptstr') && $mail->viewData['postalLine'] === null);
    Mail::assertSent(CampaignMail::class, fn (CampaignMail $mail) => $mail->hasTo('reader@example.test')
        && $mail->build()->hasFrom('post@example.test', 'Platform') && str_contains($mail->rendered->html, 'Hauptstr'));
});

it('sends content that is a whole document as it is, and reads the text part from its body', function (): void {
    $this->campaign->content = '<!doctype html><html><head><title>Klangwerk</title><style>.a{color:red}</style></head><body><h1>Our concert</h1><p><a href="{{ unsubscribe_url }}">Unsubscribe</a></p></body></html>';
    $subscription = $this->service->subscribe($this->choir, 'fan@example.test');

    $mail = app(CampaignRenderer::class)->render($this->campaign, $this->choir, $subscription);

    expect(substr_count(strtolower($mail->html), '<html'))->toBe(1)
        ->and($mail->html)->toContain(route('marketing.unsubscribe', $subscription->token))
        ->and($mail->text)->toStartWith('Our concert')->not->toContain('color:red');
});

it('sends without asking for a contact', function (): void {
    $this->service->subscribe($this->choir, 'fan@example.test');

    app(CampaignSender::class)->queue($this->campaign);

    expect(Message::query()->sole()->status)->toBe(Message::STATUS_SENT);
    Mail::assertSent(CampaignMail::class, 1);
});

it('sends a single mail without asking for a contact', function (): void {
    $subscription = $this->service->subscribe($this->choir, 'fan@example.test');

    expect(app(SingleSend::class)->send($this->campaign, $this->choir, $subscription)->wasSent())->toBeTrue();
});

it('is not stopped by an opt-out towards the installation, and still by the suppression list', function (): void {
    $this->service->subscribe($this->own, 'fan@example.test');
    Contact::query()->update(['do_not_contact' => true]);
    $this->service->subscribe($this->choir, 'fan@example.test');
    $this->service->subscribe($this->choir, 'objector@example.test');
    app(SuppressionService::class)->suppress('objector@example.test', Reasons::COMPLAINT);

    app(CampaignSender::class)->queue($this->campaign);

    Mail::assertSent(CampaignMail::class, 1);
    Mail::assertSent(CampaignMail::class, fn (CampaignMail $mail) => $mail->hasTo('fan@example.test'));
});

it('does not opt a contact out when a mail of the separate list bounces', function (): void {
    $this->service->subscribe($this->own, 'fan@example.test');
    $this->service->subscribe($this->choir, 'fan@example.test');
    app(CampaignSender::class)->queue($this->campaign);
    $events = Event::query()->count();

    app(EspEventProcessor::class)->process(['event' => 'complained', 'message_uuid' => Message::query()->sole()->uuid]);

    expect(Event::query()->count())->toBe($events);
});

it('stays out of the preferences of everybody else, and shows nothing but itself to its own subscribers', function (): void {
    $own = $this->service->subscribe($this->own, 'fan@example.test');
    $choir = $this->service->subscribe($this->choir, 'fan@example.test');
    $only = $this->service->subscribe($this->choir, 'only@example.test');
    $handles = fn (PreferenceCenter $center) => $center->rows->map(fn (ListPreference $row) => $row->handle())->all();
    $preferences = app(SubscriptionPreferences::class);

    // By the link in a mail: whose mail it was decides.
    expect($handles($preferences->forToken($own->token)))->toBe(['own'])
        ->and($handles($preferences->forToken($choir->token)))->toBe(['choir_7'])
        // By address, as a preference centre does for somebody who is logged in: it hands over the newest
        // subscription, whichever list that is on.
        ->and($handles($preferences->forSubscription($choir)))->toBe(['own'])
        ->and($handles($preferences->forSubscription($only)))->toBe([]);
});

it('takes no sign-up through the public form of the installation', function (): void {
    $this->postJson(route('marketing.subscribe'), ['list' => 'choir_7', 'email' => 'fan@example.test'])->assertNotFound();
    $this->postJson(route('marketing.subscribe'), ['list' => 'own', 'email' => 'fan@example.test'])->assertOk();

    expect(Subscription::query()->pluck('list_handle')->all())->toBe(['own']);
});

it('neither counts towards the limit of the installation nor is held back by it', function (): void {
    config(['marketing.frequency_cap.enabled' => true, 'marketing.frequency_cap.max' => 1]);
    app(FrequencyCap::class)->record('fan@example.test', MailClass::Marketing);
    $subscription = $this->service->subscribe($this->choir, 'fan@example.test');

    app(CampaignSender::class)->queue($this->campaign);

    expect(Message::query()->sole()->status)->toBe(Message::STATUS_SENT)
        ->and(app(SingleSend::class)->send($this->campaign, $this->choir, $subscription)->wasSent())->toBeTrue()
        // An address in there would outlive the list.
        ->and(MailLogEntry::query()->count())->toBe(1);
});

it('still knows whose people they were after the list is gone', function (): void {
    $this->service->subscribe($this->own, 'fan@example.test');
    $choir = $this->service->subscribe($this->choir, 'fan@example.test');
    $events = Event::query()->count();

    app(MailingListRepository::class)->delete('choir_7');
    $this->service->unsubscribe($choir->fresh());

    expect($choir->fresh()->onSeparateList())->toBeTrue()
        ->and(Event::query()->count())->toBe($events)
        ->and(Contact::query()->sole()->do_not_contact)->toBeFalse();
});

it('starts no automation and no webhook of the installation', function (): void {
    EventFacade::fake([SubscriptionPending::class, MarketingSubscribed::class, MarketingUnsubscribed::class, CampaignSent::class]);
    app(MailingListRepository::class)->save(new MailingList(handle: 'choir_9', name: 'Ahornklang', doubleOptIn: true, separate: true));

    $this->service->subscribe(app(MailingListRepository::class)->find('choir_9'), 'fan@example.test');
    $this->service->unsubscribe($this->service->subscribe($this->choir, 'fan@example.test'));
    // Finished by the last message, and by the start of a campaign nobody is left for.
    $this->service->subscribe($this->choir, 'other@example.test');
    app(CampaignSender::class)->queue($this->campaign);
    $empty = new Campaign(handle: 'nobody', name: 'Nobody', subject: 'Nobody', listHandle: 'choir_9', content: 'Nobody');
    app(CampaignSender::class)->queue($empty);
    expect(app(CampaignRepository::class)->find('choir-mail')->status)->toBe(Campaign::STATUS_SENT)
        ->and(app(CampaignRepository::class)->find('nobody')->status)->toBe(Campaign::STATUS_SENT);
    EventFacade::assertNothingDispatched();

    $this->service->unsubscribe($this->service->subscribe($this->own, 'fan@example.test'));
    EventFacade::assertDispatchedTimes(MarketingSubscribed::class, 1);
    EventFacade::assertDispatchedTimes(MarketingUnsubscribed::class, 1);
});

it('refuses a segment, which is made of contacts nobody on the list has', function (): void {
    $this->campaign->segmentHandle = 'berlin';

    expect(fn () => app(CampaignSender::class)->queue($this->campaign))->toThrow(InvalidArgumentException::class, 'segment');
    expect(app(CampaignRepository::class)->find('choir-mail')->status)->toBe(Campaign::STATUS_DRAFT);
});

it('shows no link to a contact of the installation in the control panel', function (): void {
    $this->service->subscribe($this->own, 'fan@example.test');
    $this->service->subscribe($this->choir, 'fan@example.test');
    app(CampaignSender::class)->queue($this->campaign);
    $admin = User::make()->email('admin@example.test')->makeSuper();
    $admin->save();
    $this->actingAs($admin);
    $link = fn (string $list) => $this->withHeaders(['X-Inertia' => 'true'])->get(cp_route('marketing.lists.show', $list))->assertOk()->json('props.subscribers.0.contact_url');

    expect($link('own'))->toContain('leadhub/contacts/')
        ->and($link('choir_7'))->toBeNull()
        ->and(app(CampaignReport::class)->deliveryRows(Message::query()->get())[0]['contact_url'])->toBeNull();
});

it('lets a document that prints the preheader itself do so once', function (): void {
    $this->campaign->content = '<!doctype html><html><body><i>{{ preheader }}</i><p><a href="{{ unsubscribe_url }}">Unsubscribe</a></p></body></html>';
    $this->campaign->preheader = 'In the cathedral';
    $subscription = $this->service->subscribe($this->choir, 'fan@example.test');

    expect(substr_count(app(CampaignRenderer::class)->render($this->campaign, $this->choir, $subscription)->html, 'In the cathedral'))->toBe(1);
});

it('shows up neither on the web nor beside a contact nor on the map, also after the list is gone', function (): void {
    config(['marketing.issues.public_after_days' => 0]);
    $this->actingAs(tap(User::make()->email('admin@example.test')->makeSuper())->save());
    $contact = Contact::create(['email' => 'fan@example.test']);
    $this->service->subscribe($this->choir, 'fan@example.test');
    // Released by mistake: the button in the control panel is there for every campaign.
    $this->campaign->inArchive = true;
    $this->campaign->issueNumber = 7;
    app(CampaignSender::class)->queue($this->campaign);
    expect(Message::query()->sole()->status)->toBe(Message::STATUS_SENT);

    $look = function () use ($contact): void {
        $this->get(route('marketing.archive.show', 'choir-mail'))->assertNotFound();
        $this->get(route('marketing.archive.index'))->assertOk()->assertDontSee('choir-mail');
        expect(app(PublicIssues::class)->all())->toBeEmpty()
            ->and(app(ContactSubscriptionsPanel::class)($contact)['rows'] ?? [])->toBe([])
            ->and((new NewsletterMapObjects)->metric('newsletter', MapPeriod::lastDays(30))->value)->toBe(0);
    };

    $look();
    app(MailingListRepository::class)->delete('choir_7');
    $look();
});

it('links to its own unsubscribe page, also with a preference centre installed', function (): void {
    marketingFakePreferenceCenterClass();
    marketingFakePreferenceCenterRoute();
    $choir = $this->service->subscribe($this->choir, 'fan@example.test');
    $own = $this->service->subscribe($this->own, 'fan@example.test');
    $renderer = app(CampaignRenderer::class);

    expect($renderer->variables($this->campaign, $this->choir, $choir)['unsubscribe_url'])->toBe(route('marketing.unsubscribe', $choir->token))
        ->and($renderer->variables($this->campaign, $this->own, $own)['unsubscribe_url'])->not->toBe(route('marketing.unsubscribe', $own->token));

    $this->service->unsubscribe($choir);
    $this->get(route('marketing.unsubscribe', $choir->token))->assertOk()->assertViewHas('preferencesUrl', null);
    app(MailingListRepository::class)->delete('choir_7');
    $this->get(route('marketing.unsubscribe', $choir->token))->assertOk()->assertViewHas('preferencesUrl', null);
});

it('asks for the confirmation under the name of whoever the list belongs to', function (): void {
    config(['marketing.from.email' => 'post@example.test', 'marketing.from.name' => 'Platform']);
    $lists = app(MailingListRepository::class);
    $lists->save(new MailingList(handle: 'choir_9', name: 'Klangwerk', doubleOptIn: true, separate: true, fromName: 'Klangwerk e. V.'));
    $lists->save(new MailingList(handle: 'own_double', name: 'Ours', doubleOptIn: true));

    $this->service->subscribe($lists->find('choir_9'), 'fan@example.test');
    $this->service->subscribe($lists->find('own_double'), 'reader@example.test');

    // The fake never builds the mail, and the sender is decided in build().
    Mail::assertSent(ConfirmSubscriptionMail::class, fn (ConfirmSubscriptionMail $mail) => $mail->hasTo('fan@example.test') && $mail->build()->hasFrom('post@example.test', 'Klangwerk e. V.'));
    Mail::assertSent(ConfirmSubscriptionMail::class, fn (ConfirmSubscriptionMail $mail) => $mail->hasTo('reader@example.test') && $mail->build()->hasFrom('post@example.test', 'Platform'));
});
