# Changelog

## Unreleased

### Changed

- The webhook-manager trigger labels read "Marketing: campaign sent" and follow the CP language (German and English). The handles (`marketing.campaign.sent` …) are unchanged, receivers need no change.

### Fixed

- ESP bounces and complaints now reach the suppression list (`goldnead/statamic-suppression`). Until now `EspEventProcessor` only set the subscription to `bounced`/`complained` and opted the LeadHub contact out, so the list stayed empty and every send that asks the suppression gate (and every address without a subscription, such as a buyer or a login address) went through unchanged. A hard bounce is now suppressed (`hard_bounce`), a complaint is suppressed for the brand (`complaint`), a soft bounce is counted and promoted by the list's own threshold. The list is written last, after the subscription, message and LeadHub contact, so a problem there never undoes them. Without the suppression package or its tables the event is logged as a warning and skipped; any other failure is reported and logged, and the webhook still answers 2xx (a retry would duplicate the message event). A complaint is scoped to the brand of the message. The provider event id is the dedupe key (Lettermint, Mailgun `event-data.id`, Postmark `ID`; the two field names are unverified against live deliveries, a payload without one is not deduplicated), so a redelivery writes nothing twice. Lettermint sends `message.hard_bounced` and then `suppression.added` for the same address: one row, two `suppressed` events in the history, by design. In multi-brand mode the message lookup of an ESP event ignores the brand scope (the brand current in a webhook request is not the one that sent the mail), and an event with a known message is processed in that message's brand. Without one (Lettermint names none) every brand that holds a subscription for the address applies it: state, LeadHub opt-out and, for a complaint, a suppression row per brand. Unsubscribes stay off the list: they are a consent fact of one subscription, so an unsubscribe without a message applies only where one brand holds the address, and otherwise in the current brand with a warning.
- Series: a term saved inside the caller's database transaction (the events addon's create action, an import) no longer takes the `SyncSeriesJob` unique lock inside that transaction. The lock was taken at once, only the push was deferred by `afterCommit()`; with the cache store `database` on Postgres and the lock already held (a second term within the ten seconds of the bundle) the failed lock statement aborted the caller's transaction (`SQLSTATE[25P02]`) and its next statement, so the save ended in an HTTP 500. The listener now dispatches after the commit (`DB::afterCommit()`), and runs at once without a transaction, so there is still one job per brand per bundle.

### Upgrading

- No migration here; the `suppressions` tables come from statamic-suppression (`php artisan migrate` on a host that has not run them yet; until then the webhook still answers 2xx and nothing is listed, only a warning is logged).

## 2.44.0 - 2026-12-23

### Added

- Lists kept for somebody else (`MailingList::$separate`, `separate: true` in YAML, new column on `marketing_lists`), for a platform whose customers write to their own people. Subscribers of such a list never become LeadHub contacts, nothing is written on a contact who exists under the same address, and a send does not ask for one. The list stays out of everybody else's preference centre, and its mails link to the addon's own unsubscribe page. The suppression list still holds. See README, "A list you keep for somebody else".
- `MailingList::$fromName` (`from_name`): the sender name of the confirmation mail, and on a separate list also of campaigns that name none. The address stays that of the installation.
- Campaigns on a separate list go out without `footer.postal_line` and are not recorded as a snapshot. They neither count towards the frequency cap nor wait for it, and are not held back by a running sequence. One that names a segment is refused: a segment is made of contacts.
- What happens on a separate list stays there: no automation trigger, no webhook, no link to a contact in the control panel, nothing in the Insights figures or on the funnels map, and no page in the public archive or among the weekly issues. The public sign-up endpoint answers 404 for it; the platform calls `SubscriptionService::subscribeWithConsent()` behind a form of its own.

### Changed

- A campaign without a template whose content is a complete HTML document (`<!doctype html>` or `<html>`) is sent as it is. Until now the built-in layout was put around it, one document inside the other.
- The index and the feed of the public archive leave out a released campaign whose list is gone. Its own page already answered 404.

### Upgrading

- One migration (`add_separate_to_marketing_lists_table`: two columns on `marketing_lists`, one on `marketing_subscriptions`). `separate` is false and `from_name` empty for everything that exists, so nothing changes for any of it. Run it before the first sign-up: a new subscription writes the column.
- `separate` belongs to a list from its first subscriber on. The mark is copied to each subscription when it is created; switching the list later does not change the people already on it.

## 2.43.0 - 2026-12-08

### Added

- Public weekly issues for a site's own pages. `Services\PublicIssues` returns the sent campaigns that carry an issue number (`Campaign::$issueNumber`, new nullable column `issue_number`) and were sent at least `marketing.issues.public_after_days` full days ago (env `MARKETING_ISSUES_PUBLIC_AFTER_DAYS`, default `null` = nothing public). The text is the campaign content alone, rendered with the archive's neutral variables and cleaned of unsubscribe and preference links, tracking pixels and active markup (`Support\PublicIssueHtml`). No route is registered. See README, "Weekly issues on the open web".

### Upgrading

- One migration (`add_issue_number_to_marketing_campaigns_table`, a nullable column). Every existing campaign keeps no issue number and the feature stays off until `public_after_days` is set, so nothing is published by the update.

## 2.42.0 - 2026-11-18

### Added

- `sending.transport_attempts` (default 3, env `MARKETING_TRANSPORT_ATTEMPTS`) and `sending.transport_backoff_minutes` (default `[1, 5, 15]`): a message whose transport refused it (a refused connection, a rate limit) goes back to pending and is tried again with a backoff, and fails only after the last attempt. Only `TransportExceptionInterface` is retried; a render error or any other failure still fails at once, so nothing is delivered twice. On the `sync` queue a message fails on the first attempt.
- `sending.degraded_failure_percent` (default 5, env `MARKETING_DEGRADED_FAILURE_PERCENT`): a finished campaign with at least this share of failed messages gets `meta.delivery_degraded`, is logged with `Log::error` instead of a warning, and `CampaignSent` carries `delivery_degraded`.

### Changed

- Once a message is handed to the transport it stays `sent`. The follow-up steps (status, frequency cap, `MessageSent`, finalising) are reported one by one and no longer flip it to `failed`. Finalising counts failed messages (warning in the log, `failed` and `messages` in the `CampaignSent` data).

### Fixed

- Unsubscribing and ESP events no longer lose anything silently. The Lettermint webhook releases its dedupe mark when processing throws, so the retry applies the unsubscribe or complaint (the log carries the `event_id`). `EspEventProcessor` reports `handled` only when a subscription or message was hit, otherwise a warning with a hashed address. After `SubscriptionService::unsubscribe()` saved, the follow-up steps are guarded one by one; the unsubscribe page always answers with success and the LeadHub opt-out runs even when the timeline or tag step fails.
- The send job checks `do_not_contact` before sending, fail closed like `SingleSend` and `StartCampaignJob`.

### Upgrading

- No migration. The two retry keys are on by default (3 attempts), so a short transport outage no longer ends a campaign as failed. Set `MARKETING_TRANSPORT_ATTEMPTS=1` to keep the old behaviour.

## 2.41.1 - 2026-11-16

### Fixed

- Control Panel: the detail pages of lists (including their subscribers), campaigns, sequences and templates show the same setup screen as their listing when the addon's tables are missing, instead of a query error (HTTP 500). They carry the `brand.setup-guard` middleware of statamic-brand-context 1.27, which runs before route-model binding. The definition tables are only required under the database storage driver, as in the listings.

### Upgrading

- Requires statamic-brand-context 1.27 or newer. No migration, no new config key. With `route:cache`, the storage driver is read when the routes are cached.

## 2.41.0 - 2026-10-28

### Added

- The subscriber table of a list links each address to its LeadHub contact, resolved like the
  campaign report does (normalised address, one lookup per page, no link for readers without
  the contact permission, plain text when there is no contact).

### Fixed

- The campaign "send at" field is read in `marketing.display_timezone` (default `Europe/Berlin`,
  env `MARKETING_DISPLAY_TIMEZONE`, falls back to `app.timezone`) instead of `app.timezone`. Typing
  07:00 no longer sends at 08:00 or 09:00 on a UTC application. Stored times stay UTC and
  `app.timezone` is untouched; already scheduled campaigns do not move. The editor, the campaign
  listing and the report show scheduled and sent times in the same zone, with its abbreviation.

## 2.40.0 - 2026-10-28

### Changed (behaviour change, read before updating)

- **A campaign that already has a variant subject and an `ab_share` of 10 to 50 now sends as an
  A/B test with a winner pass instead of going to the whole audience.** Before this release the
  value was stored and ignored, so such a campaign (draft or scheduled) sent to everybody, half
  and half. There is no opt-in: after the update it is mailed to the test share first and the rest
  follows after the wait. To see which campaigns this affects, run `php artisan marketing:ab-campaigns`
  (read only) before updating; to keep the old behaviour for one of them, set its test share to 0.
- One migration runs with the update: the table `marketing_ab_decisions`, the claim on the winner
  decision.

### Added

- **A/B winner send.** A campaign with a variant subject and an `ab_share` of 10 to 50 is now tested
  on that share first (half and half between the subjects); `marketing:send-ab-winners`, scheduled
  every minute, sends the subject with the higher open rate to the rest once
  `marketing.ab.wait_minutes` (default 240) have passed. A tie, or fewer than
  `marketing.ab.min_per_variant` (default 10) delivered mails in either variant, sends variant A;
  the reason is stored in `meta.ab`. Campaigns with `ab_share` 0 send as before.

## 2.39.2 - 2026-10-23

### Fixed

- A login link whose path is written percent-encoded (`/%21/auto%6Cogin`, `/!%2Fautologin`), which
  the router reads as the same route, is cut down to its target in click tracking as well.

## 2.39.1 - 2026-10-23

### Fixed

- **A login link is no longer kept in click tracking.** A click on a link that was rewritten into
  a signed login link (`/!/autologin?…&signature=…`, statamic-identity-contracts) still forwards
  the reader to that URL, but the event row (`marketing_message_events.url`), the
  `MessageClicked` payload and the campaign report (click list and per-link breakdown) now hold
  only the page it leads to (its `to` value). Rows written earlier are cut down the same way where
  they are read: the report and the output and `url` filter of the automations node
  `marketing.message_clicked`. The old rows themselves are not rewritten, and the per-link
  breakdown does not merge an old row with a new one for the same page. Every other URL is stored
  as before.

## 2.39.0 - 2026-10-23

### Added: links in a sent mail to a page behind the login log the recipient in

A reader who clicked the link of an automation mail to a lesson landed on the login form, with a password nobody ever told them.
With `goldnead/statamic-identity-contracts` 1.3 or later installed (a `suggest`) and its `identity-contracts.autologin` switched on, the
renderer now turns every matching internal link of a **sent** mail (HTML and text part) into a signed, expiring login link for a recipient
who has an account. It does so before click tracking wraps the link: the click is counted at `/c/{uuid}`, which forwards to the login link,
which logs the recipient in and lands on the original page. A tag link whose redirect is such a page redirects through the login link too,
but only while the tag link is young: it now carries the time it was printed (`iat`, signed), and an older one (or one printed before this
release) still tags and redirects, it just logs nobody in. Known limit: inside those 14 days a tag link is a login for its person, and
unlike the other links of its mail a password change does not end it.
Previews, the web archive and recipients without an account are untouched. `marketing.auto_login` (default true) keeps this addon out of
it. Nothing changes without the identity package or while its auto login is off.

## 2.38.0 - 2026-10-22

### Added: `MessageEngagement::forMessages()`, what became of a set of mails in people

Counts, for the messages named by uuid, people (lower-cased address, once however many mails or events): `sent`, `opened` (an open that
was not a machine's, or a click), `proxy_only` (only machine opens, as Apple's Mail Privacy Protection leaves them: read or not is unknown),
`clicked` and `unsubscribed`. Read only, chunked for SQLite. The automations map uses it for the step table of a series ("Wo springen sie ab?");
the meaning of `machine` stays in this addon.

## 2.37.0 - 2026-10-21

### Added: the mail of a `marketing.send_email` step for the dry run of the map

`SendMarketingEmailAction::mailPreview(array $config, array $person)` renders the mail of a step (template mode: template, subject, list,
variables; campaign mode: the campaign) for a person made of `email`, `first_name`, `last_name`, `name`. The automations map asks for it
with `method_exists`, so every `marketing.send_email` step of a series shows its mail in the Probelauf. It renders and nothing else: no
consent, suppression, opt-out or cap is asked, no message row is written, nothing is sent, no link is rewritten to a tracking address and
no open pixel is added. The words of the person are escaped in the HTML and stay text in the subject. New: `CampaignRenderer::renderForPreview()`,
`SingleSend::previewTemplate()`.

## 2.36.0 - 2026-10-20

### Added: the newsletter as a card on the funnels map

`brand-context`'s funnels map can now point at the newsletter. It is one fixed object (type `newsletter`, id `newsletter`) linking to the campaigns list, with a note that people inside a running sequence that pauses the newsletter are left out. No on/off switch and no weekday are shown, because this addon stores neither. The card's number is newsletter-class mails sent in the period, and it is absent (not zero) when there is no newsletter campaign. No migration, no config.

## 2.35.0 - 2026-10-20

### Added: `SubscriptionService::subscribeWithConsent()`, a sign-up that records how consent was given

A subscription can now carry the consent it rests on, in `meta.consent`: the method (for example `booking_checkbox`), the list, the exact wording the person was shown (`text`, with its SHA-256 as `text_sha256`), the source, when it was given (`requested_at`) and when it was confirmed (`confirmed_at`).

- Without double opt-in the address is subscribed at once and `confirmed_at` is the time of the consent.
- With double opt-in the normal confirmation runs. `confirmed_at` stays empty until the confirmation link is used, and is written then.
- An address already subscribed is left exactly as it was, with the consent it already has.
- An empty `method`, `text` or `source`, or a `given_at` that is not a date, throws `InvalidArgumentException`.

### Added: the automation node `marketing.check_received` ("Check Mail Received")

Asks whether an address has already been sent a marketing mail, and can end the run on the answer. Modes `report` (default), `require` and `forbid`, as the check node for access does. Optional filters: `template` and `campaign` (comma-separated handles; a mail matching either counts), `within_days`, and `today` (since the start of the current day in `marketing.day_gate.timezone`). Outputs `received`, `count` and `last_at`. Counts mails with status `sent`, `bounced` or `sending` (stamped), so two parallel runs cannot both send; pending, failed, skipped and capped rows do not count. An unreadable address or a failed lookup is a failure, not a "no". `within_days` takes whole days only; 1.5 is refused, not cut to 1.

### Added: the automation node `marketing.check_tag` ("Check Subscriber Tag")

Asks whether the subscription of an address on one list carries a tag, the one a tag link put there, and can end the run on the answer. Same modes as above. With LeadHub installed the tags are read from the person's contact, where the tag link writes them; and `meta.tags` on the subscription is read in both cases. Tags are compared by slug on both sides, so "Wants Freebie" on the contact and `wants-freebie` in the node are the same tag. No subscription on the list is an answer (`has_tag` and `subscribed` both false), not a failure. Outputs `has_tag`, `subscribed` and `tags`.

### Added: `newsletter_day_gate` can also hold back "one marketing mail per day"

Two new optional fields: `one_per_day` (default off) and `email` (tokenable; empty uses the address the run is about). With `one_per_day` on, a run that has already sent this address a marketing mail today waits until tomorrow at the same time, as it does for a campaign. The node's output now carries `reason`: `campaign` or `mailed_today`.

### Upgrading

- No migration, no config.
- The two new `newsletter_day_gate` fields are optional and off by default. Graphs saved before keep their behavior; the node's output gains `reason` when it blocks.

## 2.34.0 - 2026-10-19

### Added: the newsletter leaves out people who are inside a running sequence ("one track at a time")

When `goldnead/statamic-automations` 2.31.0 or newer is installed and an automation is flagged **Pauses the newsletter**, a campaign skips every recipient who is, at send time, inside a queued, running or waiting run of such an automation. Skipped people do not get that issue later. Applies to campaigns of class `marketing`; reminders, digests, transactional mail and test sends are untouched.

- New switch on the campaign form, **Send anyway** (`meta.send_during_sequences`, `Campaign::sendsDuringSequences()`), to send to everybody regardless. Off by default.
- The number left out is counted per campaign (`meta.sequence_pause.skipped`, `Campaign::sequencePauseSkipped()`), logged, and shown on the report's overview as **Skipped: inside a running sequence**. Only people who would otherwise have received the issue are counted (not the unsubscribed, suppressed or out-of-segment).
- New `AutomationsBridge::subjectsInPausingRuns()`. Without automations, with an older release, or when automations throws, the campaign goes out exactly as before (fail-open; a failure is logged).

No migration. Nothing changes until an automation is flagged.

## 2.33.1 - 2026-10-18

### Changed: shortening a sequence cancels stranded runs through automations' public method

When the installed `goldnead/statamic-automations` is 2.28.0 or newer, `SequenceSync` closes the runs that a
shortened sequence strands by calling `Automations::cancelRunsOnMissingNodes()` instead of writing into
`automation_scheduled_jobs` and `automation_runs` itself. Older automations releases keep the direct writes as a
fallback. Same behaviour, a cleaner seam. No migration, no config.

## 2.33.0 - 2026-10-18

### Added: a thank-you text for tag links

- A `marketing.tag_links` definition can carry `thanks` (plain text) instead of `redirect`. After the POST the reader sees the existing confirmation layout with the text instead of being sent on. `redirect` stays the default; with both, `thanks` wins. A definition needs one of the two. The text is escaped.

### Upgrading

- No migration. New translation key `tag_link_thanks_title` (en, de).

## 2.32.0 - 2026-10-18

### Added: the `marketing.message_clicked` automation node

- New node `marketing.message_clicked` (class `Goldnead\Marketing\Integrations\Automations\Actions\MessageClickedAction`, group Marketing), registered as a built-in next to `marketing.send_email`. It asks whether a tracked link in one delivery was followed, so a flow can wait (`delay`), check, and split (`branch` on `clicked`): "two days after the offer, ask those who clicked, send the next lesson to the rest".
- Input `message_uuid` (token, usually `{{ nodes.send_1.message_uuid }}` from a `marketing.send_email` node), optional `url_contains` (only clicks on links containing this text count, e.g. `utm_content=offer`) and optional `ignore_within_seconds` (clicks that soon after the mail left are not counted, a filter for mail scanners that follow every link on delivery; 0 by default).
- Output `clicked` (bool), `clicks` (int), `clicked_at` and `url` of the first counted click.
- An unknown or missing message fails the node; it never answers "no click" because the lookup broke. Test runs pass without a message.
- The node does not wait and writes nothing. Needs goldnead/statamic-automations like the other nodes.

### Upgrading

- No migration, no config.

## 2.31.0 - 2026-10-18

### Added: the newsletter day gate as an automation node

- New node `newsletter_day_gate` (class `Goldnead\Marketing\Integrations\Automations\Actions\NewsletterDayGateAction`, group Marketing), registered as a built-in next to `marketing.send_email`. Put it in front of a drip mail: when a campaign is scheduled for, or already went out on, the current calendar day, the run waits and asks again at the same time the next day. Test runs never wait.
- The handle is the one sites already used for their own copy of this node, so stored graphs keep running unchanged.
- The day is drawn in `marketing.day_gate.timezone` (default `Europe/Berlin`, env `MARKETING_DAY_GATE_TIMEZONE`), not in `app.timezone`. An unknown zone falls back to Berlin.
- Needs goldnead/statamic-automations like the other nodes; without it nothing is registered and nothing else changes.

### Added: variables for `marketing.send_email` in template mode

- New optional field `variables` (key_value, tokenable). Each pair becomes an Antlers variable in the template and in the subject: `freebie_title` with the value `{{ nodes.lookup.product_title }}` prints as `{{ freebie_title }}`. The values resolve against the run like the subject does.
- A pair never replaces a built-in variable (`email`, `first_name`, `unsubscribe_url`, `sequence_unsubscribe_url`, `subject`, `list` and so on). Names that Antlers cannot print and values that are not text are skipped.
- Values are plain text. In the HTML body they are escaped, so a `<script>` in a product title arrives as text; in the subject and the plain-text part they are used as they are.
- `SingleSend::sendTemplate()` takes the same pairs as a new last argument `$variables`.

### Added: signed tag links

- New config `marketing.tag_links`: a key maps to `tags`, `redirect` (a path, which gets the application URL, or an https URL) and optionally `list`.
- New Antlers tag `{{ marketing_tag_link:key }}` prints the signed URL for the subscription the mail is sent to, or `#` for an unknown key and in the Control Panel preview. The URL carries the subscription uuid, never an address. Keys may contain hyphens.
- Two public routes under the marketing prefix, `marketing.tag-link.show` (GET) and `marketing.tag-link.apply` (POST) on `{prefix}/tag/{key}?s={uuid}`. The GET shows a page (view `marketing::tag-link`) and sets nothing, so mail scanners that open every link tag nobody. The page sends the POST itself and has a "Continue" button for readers without JavaScript. The POST sets the tags and redirects to the configured target only.
- Tags go to the LeadHub contact (created if there is none, source `marketing-tag-link`). Setting a tag twice changes nothing.
- Both routes use the signature check of the click counter, so a parameter a mail platform adds in transit does not break the link. The click counter may wrap the link like any other.
- The tag is added to Statamic's allowlist for Antlers in user content (`statamic.antlers.allowedContentTags`), because without it the tag prints nothing inside a campaign or an email template.

### Upgrading

- No migration. New config keys `day_gate.timezone` and `tag_links`; publish the config again only if you want to see them in your copy.
- A site that registered its own `newsletter_day_gate` can delete that class and its registration. If both stay, the one registered last answers to the handle.
- Sites that override `marketing::layout` get the tag-link page in their look. The page uses the classes `.btn` and `.muted`.

## 2.30.1 — 2026-10-18

### Fixed: campaign mails from a template file are not framed twice

- The template-file fallback handed to `statamic-email-templates` now says `branded => false`. A template file is a complete layout with its own header and footer; with a branded layout configured it was framed a second time and, on a phone, the mail came out wider than the screen. Needs statamic-email-templates 2.9.1 or newer to take effect; with older versions the key is ignored and nothing changes.

### Upgrading

- No migration, no new config key.

## 2.30.0 — 2026-10-17

### Changed

- Settings: the addon now declares `settingsNavParent()` (`[section, name]` of its own Control Panel navigation entry). With statamic-brand-context 1.16 or newer its settings show as the sub-item "Einstellungen" under that entry; addons without a navigation of their own share one "Addon-Suite" page under Settings. Older brand-context versions ignore the method and keep the previous layout.

### Upgrading

- No migration, no new config key.

## 2.29.0 — 2026-10-17

### Added: Lettermint als Quelle für Bounces, Beschwerden und Abmeldungen

- Neue Route `POST {prefix}/webhooks/lettermint` (Standard `!/marketing/webhooks/lettermint`). Sie prüft die
  HMAC-SHA256-Signatur (`X-Lettermint-Signature`, `t=…,v1=…`, `X-Lettermint-Delivery` muss `t` entsprechen,
  300 Sekunden Toleranz) und reicht das Ereignis an den bestehenden `EspEventProcessor` weiter. Ungültige
  Signatur: 401, ohne Seiteneffekt. Ohne Secret bleibt die Route zu (404).
- Abgebildet werden `message.hard_bounced` (Kontakt gesperrt), `message.soft_bounced` (nur Protokoll, keine
  Sperre), `message.spam_complaint`, `message.unsubscribed` und `suppression.added` für Adressen mit Grund
  `hard_bounce`, `spam_complaint` oder `unsubscribe`. Alles andere wird quittiert und ignoriert.
- Wiederholte Zustellungen derselben Ereignis-ID werden nur einmal verarbeitet.
- Neuer Schlüssel `marketing.lettermint.webhook_secret` aus `MARKETING_LETTERMINT_WEBHOOK_SECRET`
  (das `whsec_…` aus dem Lettermint-Dashboard, mit Präfix).

## 2.28.0 — 2026-10-17

### Added: Kopfzeilen aus der Umgebung

- `delivery.mail_headers` lässt sich jetzt aus `MARKETING_MAIL_HEADERS` füllen (`Name: Wert;Name2: Wert2`).
  Die Zeilen hängen an jeder Mail des Addons (Kampagne, Testversand, Sequenz, Double-Opt-in), an keiner
  fremden. Leer bleibt alles wie bisher.

## 2.27.0 — 2026-10-16

### Added: Ein-Klick-Bewertung einer Ausgabe

- **Drei Variablen für den Mailfuß:** `{{ rating_good_url }}`, `{{ rating_ok_url }}`,
  `{{ rating_bad_url }}` (Gut, In Ordnung, Schlecht). Signierte Links auf `!/marketing/feedback/{zustellung}/{stufe}`,
  im Versand je Zustellung, im Testversand eine Vorschau ohne Speichern, sonst `#`. Sie laufen nicht durch den
  Klick-Zähler, sondern zählen selbst.
- **Der Klick zählt sofort.** Eine Stimme je Zustellung (Tabelle `marketing_ratings`), die letzte Wahl gilt.
  Die Danke-Seite (`marketing::rating`, im Layout der Site überschreibbar wie alle öffentlichen Seiten)
  bietet ein freiwilliges Feld „Magst du sagen, warum?“; der Satz hängt an derselben Stimme und überlebt eine
  spätere Änderung der Wahl. Bekannte Link-Scanner (`MachineOpen`) sehen die Seite, schreiben aber keine Stimme.
- **Auswertung im CP:** neuer Reiter „Bewertungen“ im Kampagnenbericht mit Zahl je Stufe, Liste samt
  Begründungen und CSV-Export.
- Migration `2026_10_16_000001_create_marketing_ratings_table`: nur Marke, Zustellung, Kampagne, Wahl, Text, Zeit.

## 2.26.2 — 2026-10-13

### Fixed: the hidden preheader no longer carries a tiny invisible font

The preheader the renderer injects into layouts without their own `{{ preheader }}` (and the one
in the block layouts) was styled `font-size:1px;line-height:1px`, the block layouts also with the
page colour as text colour. That is the combination SpamAssassin's `FONT_INVIS_MSGID` (2.5 points)
looks for. The three properties are gone; `display:none`, `max-height:0`, `overflow:hidden`,
`mso-hide:all` and `opacity:0` still hide the snippet, and inbox clients still read it as the
preview text. Same change as email-templates 2.8.1.

## 2.26.1 — 2026-10-13

### Fixed: the text part of a template send carries the mail, not only the footer

A template send (`marketing.send_email` with a template) has no campaign content, and the
text/plain part was made from that empty content: it held the unsubscribe line and the postal
address and nothing else. SpamAssassin flags that as `MPART_ALT_DIFF` (0.7 points) because the
HTML and text alternatives say different things. The text part now comes from the template's own
plain text when the email-templates entry has one, otherwise from the rendered template HTML
(head, style and hidden preheader removed, links written as `text (url)`).

## 2.26.0 — 2026-10-01

### Fixed: Kampagnenserie, Runde 5

- **Nie nach dem Konzert.** Ein Serien-Kind, dessen geplante Versandzeit am oder nach dem Beginn
  seines Termins läge (VVK + N Tage, oder eine Uhrzeit später als das Konzert), wird nicht angelegt
  (`skipped_too_late`) bzw. entfernt und ins Log geschrieben. Zusätzlich verweigert
  `StartCampaignJob` jedes Serien-Kind, dessen Konzert schon begonnen hat: Log-Fehler, niemand
  bekommt etwas.
- **Sync entkoppelt.** Termin-Ereignisse laufen nicht mehr synchron im CP-Request, sondern stoßen
  `SyncSeriesJob` an: nach dem Commit, `ShouldBeUnique` je Marke für zehn Sekunden (ein Import mit
  dreißig Terminen = ein Lauf), Marke im Job. Mit dem `sync`-Treiber läuft er sofort wie bisher; der
  tägliche Befehl bleibt.
- **Kein Überschreiben eines laufenden Versands.** Der Abgleich schreibt ein Kind nur zurück, solange
  es noch wartet oder geplant ist: unter Eloquent als `UPDATE … WHERE status IN (…)`
  (`EloquentCampaignRepository::saveIfStatusIn()`), mit Dateien durch erneutes Lesen direkt vor dem
  Schreiben.
- Ein Kind, das mit seinem Vorverkaufsdatum verschwindet, zählt als `removed` und steht im Log.
- Ohne Tabelle `leadhub_postal_codes` (LeadHub mit Dateien) bricht der Lauf nicht mehr ab; Orte ohne
  Koordinaten fehlen dann nur bei den weiteren Konzerten.
- Ticket- und Termin-Links nur noch `http(s)`; sonst entfällt Knopf bzw. Link.
- Dunkelmodus färbt nur die Überschriften der Bausteine um, nicht jede `h3` im Text.
- `managed_by.url` am Segment ist relativ, damit CLI- und CP-Lauf denselben Wert schreiben; das
  Segment wird nur angefasst, wenn sich Regel, Name oder Vermerk wirklich ändern.

### Changed: Bausteine wie in der ANDERS-Mail

- **Schriftgrößen** des Terminkastens nach der ANDERS-Mail als Vorgabe, je Baustein einstellbar wie
  die Farben: Datum 24 px, Ort 18 px, Adresse 16 px/165 % in der Textfarbe (neues Feld), Knopf
  14 px regulär. Der Text-Baustein hat eine einstellbare Überschriftgröße (Vorgabe bleibt 22 px,
  damit vorhandene Layouts beim nächsten Speichern nicht umspringen; die ANDERS-Überschrift ist 36).
- **Text vor und nach dem Kasten.** `{{ terminkasten }}` und `{{ weitere_termine }}` auf einer
  eigenen Zeile im Kampagnentext setzen Kasten bzw. Liste genau dorthin, im Stil des gleichnamigen
  Bausteins im Layout (sonst im Theme). Steht ein Platzhalter im Text, tritt der feste Baustein des
  Layouts zurück, die Mail zeigt ihn nie doppelt. Die Hilfe unter dem Editor nennt sie bei
  Serien-Vorlagen und -Kindern, zusammen mit den Termin-Feldern.
- **Preheader in der Mail.** Block-Layouts zeigen ihn wie ANDERS als Kopfzeile über der Mail, mit
  „Im Browser lesen", wenn es eine Webfassung gibt (`web_url`), und versteckt als erste Zeile für
  die Postfach-Vorschau; jedes andere Layout (eingebaut oder von Hand) bekommt die versteckte Zeile
  nach `<body>`, sofern es `{{ preheader }}` nicht selbst ausgibt. Platzhalter im Preheader werden
  eingesetzt.
- **Weitere Konzerte** schreiben das Datum wie der Kasten („Samstag, den 05.12.26 um 20 Uhr"), in
  einem Stück ohne Umbruch, Stadt und Ort darunter.

### Added: VVK-Serie, weitere Termine, Terminkasten-Bausteine

- **VVK-Serie.** Neue Serien-Einstellung `anchor`: `concert` (wie bisher, `days_before`) oder
  `presale` mit `days_after_presale` (Vorgabe 0): Versand am Tag des Vorverkaufsstarts (+ N) um
  `send_time`, nie vor dem Beginn des Vorverkaufs. Termine ohne Vorverkaufsdatum werden
  übersprungen und als `skipped_no_presale` gezählt (im Editor wie „ohne PLZ"); läuft der
  Vorverkauf schon und kommt das Konzert noch, geht die Mail sofort nach Freigabe. Braucht
  `presale_starts_at` aus statamic-events 2.7; davor wird jeder Termin einer VVK-Serie übersprungen
  und der Editor sagt es. Das Segment heißt dann „Vorverkauf: <Stadt> <PLZ> (<km> km)".
- **Momentaufnahme erweitert** (`meta['event']`): `weekday` („Samstag"), `date_short` („17.10.26"),
  `time_label` („20 Uhr" / „20:30 Uhr"), `street`, `presale_starts_at`, `presale_date`, in der
  Zeitzone des Termins.
- **Weitere Termine** (`meta['more_events']`, Einstellungen `more_enabled`, `more_radius_km` 100,
  `more_limit` 3): spätere, nicht abgesagte Termine derselben Auswahl, deren Ort höchstens so weit
  vom Ort dieses Termins liegt — Abstand über LeadHubs `PostalCode::distanceKm()` zwischen den
  Koordinaten des Termins oder seiner PLZ. Nur Anzeige; die Zielgruppe bleibt der Umkreis des
  Haupttermins. Die Termin-Listener gleichen deshalb jetzt alle Serien ab statt nur den einen
  Termin, und hören auch auf `OccurrencePresaleChanged` (statamic-events 2.7).
- **Bausteine „Terminkasten" und „Weitere Termine"** für Block-Layouts, nach den ANDERS-Mails:
  Tag in Worten, Ort in der Akzentfarbe, Straße, „PLZ Stadt", Knopf „Tickets buchen" (Beschriftung
  einstellbar), bzw. eine Zeile je weiterem Termin mit Link. Farben aus dem Layout-Theme, je Baustein
  überschreibbar (Hintergrund, Akzent, Knopf). Ohne Termin bzw. ohne weitere Termine entfällt der
  Baustein ganz. Tabellen, Inline-Styles, Knopf als `bgcolor`-Tabelle wie der Knopf-Baustein,
  Spalten unter 620 px untereinander. Die Layout-Vorschau zeigt sie mit Beispielterminen;
  `{{ more_events }}…{{ /more_events }}` und die Felder darin gelten nicht als unbekannte Variablen.
- **Segmente von der Serie verwaltet:** SeriesSync setzt `managed_by` (statamic-leadhub 2.15) beim
  Anlegen und beim Abgleich — `Serie „<Vorlagenname>"` mit Link auf die Vorlage. Auf älterem
  LeadHub entfällt das Feld still, der Abgleich läuft weiter.
- Die Zielgruppe auf der Freigabe-Seite und die Empfängerzahl in der Kinderliste der Vorlage
  verlinken auf das Segment in LeadHub. Die Freigabe zeigt beim Termin „Vorverkauf ab …".
- `SeriesSync::EMPTY_RESULT` und der Sync-Rückgabewert tragen zusätzlich `skipped_no_presale`.

### Added: Kampagnenserie aus Terminen (Backend)

Für jeden kommenden Termin aus `statamic-events` entsteht aus einer Vorlage-Kampagne automatisch eine
Kampagne an die Kontakte im PLZ-Umkreis des Termins, N Tage vorher eingeplant — und erst nach einer
Freigabe wird sie wirklich versendet. Was in MailerLite Handarbeit war (je Konzert eine Kampagne, je
Konzert ein Umkreis-Segment), läuft jetzt über den Terminkalender.

**Die Serie ist eine Kampagne.** Eine Kampagne mit `status = series` ist die Vorlage; Inhalt, Betreff,
Liste, Layout, Marke, Mailklasse kommen aus dem normalen Kampagnen-Editor, die Serien-Einstellungen
(Umkreis, Tage vorher, Uhrzeit, Ereignis-Auswahl) liegen in `meta['series']`. Erzeugte Kampagnen
tragen den neuen Status `awaiting_approval`: nicht sendbar, nicht in `due()`, von
`marketing:send-scheduled` ignoriert. Erst `CampaignSender::approve()` — per CP-Endpunkt, Rechte wie
„Planen" — stellt sie auf `scheduled`; `withdraw()` nimmt die Freigabe zurück.

**Ein idempotenter Sync ist der Kern** (`src/Series/SeriesSync.php`). Schlüssel sind
`source_key = "occurrence:<uuid>"` und `series = <handle der Vorlage>`; zweimal laufen ändert nichts.
Je Termin entsteht ein LeadHub-Segment „Konzert: <Stadt> <PLZ> (<km> km)" mit der vorhandenen
`geo`-Bedingung (`within_km`) — Flo sieht dasselbe wie heute. Absagen und Löschungen räumen die
nicht gesendeten Kinder und deren Segmente weg, Gesendetes bleibt unangetastet. Auslöser: Listener
auf `OccurrenceScheduled/Rescheduled/Cancelled`, der tägliche `marketing:series-sync` und das
Speichern einer Vorlage.

**Fail closed für Serien:** Hat eine erzeugte Kampagne ihr Segment nicht (fehlend, inaktiv, oder
LeadHub kann es nicht auflösen), bekommt sie **niemand** — mit Fehler im Log. Das bestehende
fail-open für gewöhnliche Kampagnen bleibt unverändert. Das gilt jetzt auch für ein **leeres oder
fehlendes Segment-Handle** (vorher ging so eine Kampagne an die ganze Liste); im CP sind Liste und
Segment einer Serien-Kampagne gesperrt.

**Nach Review nachgezogen:** Das Segment heißt `series-<Vorlage>-<Termin-UUID>`, je Vorlage und Termin
eines (zwei Vorlagen mit verschiedenem Radius überschrieben sich vorher). Vorlagen sind im CP
bearbeitbar (und lösen den Sync beim Speichern aus); Löschen einer Vorlage räumt ihre ungesendeten
Kinder und unbenutzten Segmente sofort weg. Der Termin-Listener fängt Fehler ab und meldet sie, statt
die Aktion der Termine-Erweiterung zu brechen; die Segment-Anlage verträgt einen parallelen Lauf.
Kinder entveröffentlichter oder aus `event_ids` genommener Termine werden entfernt; ein freigegebenes
Kind mit vergangener Sendezeit bleibt freigegeben; `unschedule()` stellt ein Serien-Kind wieder auf
`awaiting_approval` statt auf Entwurf; die Automations-Aktion „E-Mail senden" lehnt Vorlagen und
wartende Kinder ab.

`{{ event:city }}`, `{{ event:date }}` & Co. stehen im Betreff, Preheader und Inhalt
(`meta['event']` als Momentaufnahme, beim Sync nachgezogen); die Vorlage zeigt in der Vorschau
Beispielwerte. `statamic-events` bleibt optional (`suggest`, Brücke hinter `class_exists`), der
LeadHub-Constraint steigt dafür auf `^2.14` (Geo-Segmente).

### Added: Kampagnenserie im CP (Vorlage, Liste, Freigabe)

**Liste:** Reiter „Alle", „Wartet auf Freigabe" und „Serien" mit Zähler über der Kampagnenliste
(`?status=` in der Adresse, ersetzen die leeren gespeicherten Ansichten). Status stehen jetzt in der
Sprache des CP („Entwurf", „Serie", „Wartet auf Freigabe" …) statt als Rohwert; neue Spalte
„Versand" mit „sofort nach Freigabe" für wartende Kampagnen ohne Zeit. Unter dem Namen sagt eine
Vorlage, wie viele Kampagnen sie erzeugt hat, ein Kind seinen Termin.

**Editor:** Abschnitt „Als Serie für Termine" mit Schalter (Entwurf ↔ Vorlage, zurück nur ohne
Kinder), Umkreis, Tage vorher, Uhrzeit, Events (leer = alle), Land und der Platzhalter-Hilfe
`{{ event:city }}` & Co. Darunter die erzeugten Kampagnen mit Stadt, Termin, Versand, Status und
Kontakten im Umkreis, plus der Hinweis „N Termine ohne Postleitzahl werden übersprungen" (live
gezählt, `SeriesSync::missingPostalCodes()`). Speichern meldet das Sync-Ergebnis. Ohne
`statamic-events` steht dort nur ein Satz. Vorlagen zeigen keinen Versand-Block und kein
Segment-Feld; Kinder zeigen den Weg zur Vorlage und Liste/Segment gesperrt. Die Live-Vorschau
rendert `{{ event:… }}` mit dem Beispieltermin bzw. der Momentaufnahme des Kindes.

**Freigabe:** Die Seite einer wartenden Kampagne fasst zusammen, was rausgeht (Betreff mit
eingesetzten Platzhaltern, Absender, Segment mit Kontaktzahl, Liste, Termin, Versandzeit oder
„sofort nach Freigabe") neben der Vorschau der Mail. „Freigeben" ist die Hauptaktion im Kopf (mit
Rückfrage, auch in der Befehlspalette), eine freigegebene Kampagne bietet „Zurückziehen". Fehler
der Freigabe erscheinen wie die übrigen Versandfehler über der Seite.

Neue Validierung beim Speichern: `series_enabled`, `series.radius_km` (1–1000),
`series.days_before` (0–365), `series.send_time` (`H:i`), `series.event_ids`, `series.country`
(zwei Buchstaben). Fehlt `series_enabled` im Request, bleibt die Serie wie sie ist.

### Changed: Kampagnenserie im CP, zweite Runde

- **Eine wartende Kampagne ist bearbeitbar** (Text, Betreff, Preheader; Liste und Segment bleiben
  gesperrt). Speichern lässt sie auf „Wartet auf Freigabe"; der Abgleich zieht weiter nur
  Termin-Momentaufnahme, Versandzeit und Segmentregel nach und lässt den Text stehen. Der Editor
  zeigt dann keinen Versand-Block, sondern den Weg zur Freigabe, und zählt das eigene
  Umkreis-Segment live statt LeadHubs noch leerer Mitgliedschaft.
- **Freigabe-Seite:** Zeile „Preheader" (mit eingesetzten Platzhaltern), der Absender, der wirklich
  verwendet wird (Marken-Absender aus `settings.mail` vor dem der Kampagne, dieselbe Reihenfolge wie
  `CampaignMail`, neu als `CampaignMail::senderUnder()`; eine verweigernde Marke steht als Warnung
  da), „Testmail an mich senden" (dieselbe Route und dasselbe Recht wie im Editor, mit den Angaben
  dieses Termins), Desktop/Handy-Umschalter an der Vorschau und der Satz „Ohne Freigabe geht diese
  Mail nicht raus" mit Versandzeit.
- **Liste:** Betreffzeilen von Kindern mit eingesetztem Termin (`CampaignRenderer::headline()`),
  Kontakte im Umkreis als Empfängerzahl wartender und geplanter Kinder (fünf Minuten gecacht),
  relative Zeit unter dem Versand („in 12 Tagen"), ein sichtbarer Knopf „Prüfen" an wartenden
  Zeilen, und der Reiter „Wartet auf Freigabe" nach nächstem Versand sortiert (sofortige zuerst).
  Der Name einer wartenden Kampagne führt zur Freigabe.
- **Brotkrumen:** Kampagnen-, Sequenz-, Listen- und Layout-Seiten heißen „Marketing / Kampagnen"
  usw. statt „Marketing / Übersicht" — der Übersichts-Eintrag beanspruchte bisher jede Adresse
  unter `marketing/`.
- Die Vorschau begrüßt eine Beispielperson („Hallo Alex,") statt „Hallo ,".

### Changed: Kampagnenseite vor dem Versand, Vorlagen-Vorschau, Absender eines Kindes

- **Kein Bericht vor dem Versand.** Die Seite einer Kampagne zeigt die Kennzahlen-Reiter erst ab
  `sending`/`sent` (für alle Kampagnen, nicht nur Serien-Kinder). Davor stehen der Verlauf
  („Geplant …") und „Geht an bis zu N Abonnent:innen der Liste" — die abonnierten Mitglieder der
  Liste, durch das Segment live eingegrenzt wie beim Versand; Sperrliste und Abmeldungen fallen erst
  dort heraus. Auf der Freigabe steht dieselbe Zahl neben „N Kontakte im Umkreis".
- **Vorschau einer Vorlage mit echtem Termin.** Hat die Vorlage schon Kampagnen erzeugt, rendert die
  Live-Vorschau mit dem Termin der ersten (Auswahl „Vorschau für" in der Vorschau-Leiste), die
  gespeicherte Vorschau ebenso; der Beispieltermin nur, solange es keinen gibt.
- **Absender eines Kindes nur lesend**, mit dem wirklich verwendeten Absender wie auf der Freigabe,
  statt der Eingabefelder mit ihren Hinweisen zur Marken-Konfiguration.

## 2.25.1 — 2026-09-25

### Fixed

- `resources/lang/de.json` no longer translates Statamic's "List", "Schedule" and "Sender" globally ("List" read "Verteiler" on every Statamic screen). The campaign editor uses keys under `marketing::campaigns`.

## 2.25.0 — 2026-09-22

### Added: ein Layout lässt sich auch aus Bausteinen bauen

Ein Layout war bisher rohes Mail-HTML in einem Code-Editor. Das kann Adrian, und deshalb ist es
nie aufgefallen — für ein Addon, das an andere verkauft wird, ist es die falsche Einstiegshürde.
Wer ein Layout anlegte, bekam das Standard-HTML vorgesetzt und musste Tabellen-Layout,
Inline-Styles und die Eigenheiten von Outlook selbst beherrschen.

Beim Anlegen steht jetzt eine Wahl: **Baukasten** oder **HTML schreiben**. Der Baukasten ist
Statamics eigener Replicator mit sieben Bausteinen — Kopf, Text, Bild, Knopf, Trenner, Abstand,
Fuß — und dem Inhalts-Baustein, der die Stelle markiert, an der der Text der Kampagne einläuft.
Absichtlich wenige: der Satz deckt jede Mail ab, die dieses Addon verschickt, und jeder einzelne
Baustein kommt in jedem Postfach an. Kein eigener Editor, weil Sortieren, Klappen, Abschalten
und Duplizieren beim Replicator schon fertig sind und aussehen wie der Rest des CP.

**Der Zuschnitt ist der eigentliche Punkt: Blöcke sind eine zweite Eingabe, kein zweiter
Ausgang.** Beim Speichern übersetzt `Services\BlockLayoutCompiler` sie zu Mail-HTML, und das
landet in derselben `html`-Spalte, die ein handgeschriebenes Layout auch füllt. `CampaignRenderer`,
der Versand, `SendSnapshot`, `ArchiveDocument` und die Kampagnen-Vorschau lesen weiter genau
einen HTML-String und wurden nicht angefasst. Kein Test an diesen Stellen musste geändert werden
— das ist der Beleg, nicht die Behauptung.

Dass „Mail-HTML" nicht „HTML" heißt, steckt im Übersetzer: Tabellen statt Boxen, weil Outlook
über Word rendert und weder Flexbox noch Grid kennt; Inline-Styles, weil Gmail den `<head>`
wegwirft, sobald es die Mail in einen Thread einklappt; die Schrift an jedem `<td>`, weil
Vererbung in Outlook nicht verlässlich ist; der Knopf als einzellige Tabelle mit `bgcolor`, weil
ein gestyltes `<a>` dort ein farbloser Link bleibt. Das eine `<style>` im Kopf trägt nur Dinge,
ohne die die Mail vollständig funktioniert — die Handy-Breite und `prefers-color-scheme` —, und
genau das macht der Hell/Dunkel-Schalter der Vorschau an einem Block-Layout sofort sichtbar.

Farben und Schrift stehen an **einer** Stelle (`BlockLayoutCompiler::THEME`), nicht an den
Blöcken. Damit hat die Theme-Anpassung je Marke später einen Ort zum Andocken, statt sich durch
zwanzig Blockdefinitionen zu ziehen.

Zwei Dinge, die das Addon dabei ausdrücklich sagt statt sie zu verschweigen:

- **Der Typ ist nach dem Anlegen fest.** Ein HTML-Layout wird nicht zum Baukasten und umgekehrt.
  Es gäbe keinen ehrlichen Weg zurück: HTML ließe sich nur in Blöcke *raten*, und ein Wechsel auf
  HTML würfe die Blöcke ersatzlos weg. Wer wechseln will, legt ein neues Layout an — und liest
  das schon beim Anlegen, nicht erst nach einem Nachmittag Arbeit.
- **`html` ist für ein Block-Layout ein abgeleiteter Wert.** Wer die Spalte von Hand ändert, über
  die API oder in der Datenbank, verliert es beim nächsten Speichern. Das steht als Kommentar an
  der Migration und an den Spalten, als Hinweis unter dem Editor, und als Test.

Was ein Baustein nicht hergibt, sagt der Editor, statt es wegzuwerfen. Ein Knopf, dessen Ziel
keine benutzbare Adresse ist, fiele sonst lautlos aus der Mail — Beschriftung eingetippt, Ziel
eingetippt, und im Postfach fehlt er. Die häufigste Eingabe, `www.example.com`, bekommt ihr
`https://` jetzt einfach dazu; was danach noch übrig bleibt, erscheint als Warnung neben der
Vorschau, zusammen mit dem Namen des Bausteins. Dasselbe für ein Bild, dessen Datei inzwischen
gelöscht wurde. Und weil `Assets::process()` bei einer gelöschten Datei mitten aus der Kette
heraus wirft, ist das eine Ablehnung am Feld und in der Vorschau ein Fehlertext — vorher wäre es
eine 500er-Seite gewesen, beim Speichern und bei jedem Tastendruck.

Das `{{ content }}`-Loch bleibt auch im Baukasten Pflicht. Im HTML-Weg ist es ein Befund in der
Vorschau; im Baukasten gibt es eine Zeile dafür, also ist es eine harte Ablehnung am Feld: genau
ein Inhalts-Baustein, keiner zu wenig (die Mail käme leer an) und keiner zu viel (die Kampagne
käme doppelt an). Eine abgeschaltete Zeile zählt nicht mit.

Bestehende Layouts bleiben unverändert und öffnen weiter im Code-Editor. Es wird nichts
konvertiert; die Migration setzt nur `type = 'html'` und lässt `blocks` leer. Neue Spalten:
`marketing_templates.type` und `marketing_templates.blocks` (longText, damit sie sich auf SQLite
und MySQL gleich verhält).

### Changed: die Vorschau steht neben dem Formular, nicht darunter

Eine Live-Vorschau gibt es im Kampagnen-Editor seit 2.15.0, und sie aktualisiert beim Tippen.
Nur zu sehen war sie praktisch nie: sie saß als Panel unter dem Inhaltsfeld, ganz unten in der
Hauptspalte, und sie war zugeklappt (`showPreview = false`). Wer eine Kampagne öffnete, sah also
zuerst gar keine Vorschau, und der Weg dorthin war scrollen und klicken. Eine Live-Vorschau, um
die man bitten muss, ist keine Live-Vorschau, sondern ein Knopf, der eine Seite rendert.

Der Kampagnen-Editor folgt jetzt dem Muster, das der Layout-Editor schon hatte: Formular links,
Mail rechts, beim Öffnen sichtbar, mit Gerätewahl Desktop/Handy. Das Formular behält seine
bisherigen zwei Spalten und nimmt drei Fünftel, die Vorschau zwei — auf einem 1920px-Fenster
sind das rund 640px für die Mail, die Breite, auf die Mail-HTML gebaut wird. Unter `2xl` stapelt
es sich wieder, weil zwei halbe Spalten in einem 1280px-Fenster keine von beiden benutzbar
lassen; die Vorschau bleibt dabei offen und steht direkt hinter dem Inhaltsfeld.

Wer sie zuklappt, bekommt sie nicht bei der nächsten Kampagne wieder vorgesetzt: die
Entscheidung liegt im `localStorage` (`marketing.campaign.preview.open`). Jeder Zugriff darauf
ist abgesichert — in einem privaten Fenster wirft schon der Lesezugriff, und eine ungeschützte
Abfrage hätte nicht die Einstellung gekostet, sondern die ganze Seite.

Am `sandbox=""` des Rahmens und an der Content-Security-Policy der Vorschau-Route ändert das
nichts. `tests/js/preview-sandbox.test.js` hält beide Editoren weiter darauf fest.

### Changed: die Editor-Seiten nutzen die volle Fensterbreite

Kampagnen-, Layout- und Sequenz-Editor steckten in Statamics `max-w-page` (85rem = 1360px). Zwei
Spalten darin sind je rund 660px — für einen HTML-Code-Editor neben einer Mail-Vorschau zu
schmal, während rechts und links Rand leer bleibt. Die drei Seiten tragen jetzt
`data-marketing-full-bleed` und heben den Deckel auf: gemessen im laufenden CP 1360px vorher,
1622px nachher, bei einem 1920px-Fenster. Die Listen-Seiten behalten ihn, das sind keine
Editoren.

Die Regel steht **unlayered** in `resources/css/cp.css`, und das ist der Punkt: im CP steht
`addon-utilities` vor `utilities`, und die spätere Schicht gewinnt unabhängig von der
Spezifität. Dieselbe Regel in `@layer addon-utilities` verliert still gegen Statamics
`max-w-page` — der Selektor trifft, die Regel steht im Inspector, und die Breite bleibt bei
1360px. In `statamic-automations` war genau das dreizehn Monate lang so gebaut und hat nie
gewirkt. Der `addon-utilities`-Block bleibt für die eigenen Klassen dieses Addons richtig; nur
die Überschreibung gehört heraus.

### Added: Hell/Dunkel in der Vorschau

Neben der Gerätewahl steht in beiden Editoren ein zweiter Schalter. Gemeint ist nicht das Thema
des Control Panels, sondern das des Empfängergeräts: Apple Mail, Gmail und Outlook legen eine
Mail auf einem dunkel gestellten Gerät auf dunkles Papier und lassen
`prefers-color-scheme: dark` im Mail-HTML greifen. Bisher ließ sich das nur herausfinden, indem
man sich eine Testmail schickte und die Einstellung des eigenen Telefons umstellte.

Der Rahmen bekommt dafür `color-scheme: dark`, was die Medienabfrage **im gerahmten Dokument**
umschaltet, dazu ein dunkles Blatt darunter (`--marketing-email-canvas-dark`).

Die Entscheidung, dass die Vorschau-Fläche dem CP-Thema **nicht** folgt, bleibt bestehen und
wird durch diesen Schalter nicht aufgeweicht — er ist eine ausdrückliche Wahl des Benutzers, kein
Automatismus. Der Kommentar an `--marketing-email-canvas` sagt jetzt beides.

## 2.24.1 — 2026-09-22

### Fixed: installierbar auf aktuellem Statamic 6

Das Paket verlangte `inertiajs/inertia-laravel ^1.0|^2.0`. Statamic 6.33.0 ist die erste
Version, die `^2.0 || ^3.0` erlaubt, und löst dort auf v3 auf — wer sie einsetzt, konnte dieses
Addon nicht mehr installieren.

Die Anforderung steht jetzt auf `^2.0 || ^3.0`, wie in `statamic-brand-context`. Am Code war
nichts zu tun: von Inertia werden nur `Inertia::render` (15 Stellen) und der Typ
`Inertia\Response` genutzt, keine eigene Middleware, kein `Inertia::lazy`, kein `assertInertia`.
Die v3-Entfernung `LazyProp` trifft nichts, `SessionKey` ist lediglich nach `Support/` umgezogen,
und die Page-Payload ist unverändert. 751 Tests unter Inertia 3.3.4, dasselbe Ergebnis wie unter
v2.

**Wirksam erst zusammen mit `statamic-leadhub` 2.12.1.** Dieses Paket verlangt LeadHub, und
dessen ältere Tags tragen noch die enge Anforderung; solange einer davon aufgelöst wird, bleibt
Inertia 2 stehen, unabhängig von dieser Datei.

## 2.24.0 — 2026-09-20

### Fixed: an image from the Control Panel arrived broken

Bard stores an image inserted in the editor as `statamic://asset::<container>::<path>`. In an
application that reference is resolved when the field is augmented; the campaign renderer takes
the stored HTML directly and augments nothing. So the reference went into the mail verbatim, and
`src="statamic://asset::assets::logo.png"` is a broken image in every mailbox that receives it.

It surfaced only now because until 2.23.3 a campaign with an image could not be saved at all.
Fixing that opened the path that leads here.

Statamic's own `ResolvesStatamicUrls` does the same lookup but writes `$data->url()` — a path
with no host. On a web page that is exactly right; in a mail there is no current page for a
relative path to resolve against, so it would be as dead as the reference it replaced. Hence
absolute URLs, with `app.url` as the fallback for anything that has no absolute form.

A reference that no longer resolves takes the whole `<img>` with it rather than leaving
`src=""`, which draws the same broken icon. A link keeps its text and loses its href — the
sentence it sits in is still worth reading.

### Added: images are sized for a mail, not for an archive

What gets uploaded is the file from the camera: a send test on 18.09.2026 carried an image of
1114×2429 px. Weight costs more in a mail than on a page, because it is paid once per recipient
and nobody reloads an image in a mailbox. Statamic now renders a mail-sized version at twice the
display width, so it stays sharp on dense screens.

Each content image also gets a `width` attribute — Outlook reads the attribute and ignores the
CSS beside it, and without one it draws the image at its true pixel width, far past the edge of
the mail. `max-width:100%; height:auto` sits beside it for everything else.

`marketing.editor.image_width` (env `MARKETING_IMAGE_WIDTH`) sets the display width; the default
576 fits a 640px layout with 32px padding. Only images are resized — a PDF on the same path keeps
its URL — and if the image pipeline fails (no GD, a file that is not an image), the plain URL
stays: an image that is too large beats no image.

### Added: the alt text comes from the asset

`Bard\ImageNode` fills an image's alt from the asset's own `alt` field when augmenting. Our path
skips augmenting, so it is fetched here instead — an image was going out without its alternative
text even where one was maintained. An alt already on the tag wins; it is the more specific one.

Where there is genuinely none, the image gets `alt=""` rather than no attribute at all. That is
the correct marking for an image without an alternative text and removes a checker's "image
without alt attribute" finding. Nothing is invented.

### Fixed: one date format on the report page, not two

The send time in the report header read "18.9.2026, 20:03:50" while the snapshot box below it
read "18.09.2026, 18:03" — one- against two-digit numbers, with seconds against without. Half of
the impression that those were two different times was simply two formats. The header now uses
the same shape as the box.

The other half was a real two hours, and it belongs to the host: the box formatted in the
application's timezone. That is fixed in `goldnead/statamic-email-templates` v2.7.1, which
formats in `Statamic::displayTimezone()` instead. The timezone here is unchanged and still the
browser's.

## 2.23.3 — 2026-09-19

### Fixed: a campaign with an image could not be saved, and said nothing

With an image in the content, **no button on the campaign editor did anything** — Save, Send
test, Send now, all silent. No error, no toast, no rejected promise. The editor looked like it
had saved, and the work was gone on reload.

What actually happened, measured against a staging Control Panel on 19.09.2026:

```
ohne Bild   $dirty.names() -> []                     Save -> PATCH 303
mit Bild    $dirty.names() -> ['campaign-content']   Save -> keine Anfrage
```

A Bard field rewrites `<img src="https://site/assets/logo.png">` to
`<img src="statamic://asset::assets::logo.png">` the moment the page loads. That rewrite counts
as a change, so the form is dirty before anyone has typed anything. Statamic's unsaved-changes
guard hooks Inertia's `before` event and asks, through a **native `confirm()`**, whether you
really want to leave the page. Answering no — or an automated browser dismissing the dialog —
cancels the visit, and Inertia returns without firing `start` and without an error. That is the
whole of the silence.

The guard is right about leaving a page and wrong about this visit: saving *is* the resolution
of the unsaved changes. Statamic's own publish forms clear the state before they save; this
screen never touched it.

Lifting the dirty flag is not enough, and the measurement says why: at `inertia:before` the
store already answers `[]` and the dialog still appears, because Statamic installs its listener
the first time anything goes dirty and never takes it down. Only `disableWarning()` unsubscribes
it. Every visit from this screen now goes through one wrapper that does both.

**The trade, stated plainly:** `disableWarning()` cannot be undone — a later `add()` does not
re-arm it. A successful save answers 303, Inertia follows it, and Statamic arms the guard again
with the rebuilt page. A *failed* save leaves the page without it, so a plain `beforeunload` is
installed as a replacement. It catches closing the tab; it does not catch Inertia's in-app
navigation, because that hook belongs to Statamic. Narrower than the original, and the honest
limit without a change in Statamic itself.

`resources/js/support/leaveGuard.js`, covered in `tests/js/leave-guard.test.js`.

### Fixed: opening the unsubscribe link no longer unsubscribes

`GET /!/marketing/unsubscribe/{token}` ended the subscription and showed "Unsubscribed". There
was no question and no button. A single page view did it — measured on staging on 18.09.2026.

Opening a link is not an action. Outlook SafeLinks, the virus scanner on a mail gateway and a
messenger drawing a link preview all fetch every URL in an incoming message, and every one of
those fetches unsubscribed a reader who never asked — recorded with a timestamp that looks
exactly like a real click.

The addon had already decided this question for the other direction: `confirm_requires_post` is
on by default because a scanned confirmation link used to grant consent nobody had given. The
argument is the same here, only inverted, so the fix is the same shape. `GET` now renders a page
with a button; the button posts. `marketing.unsubscribe.requires_post` (env
`MARKETING_UNSUBSCRIBE_REQUIRES_POST`) turns it off for installs that want the old one-click
flow and, with it, the scanner problem.

**The RFC 8058 one-click path is untouched**, which is what Google and Yahoo require: a provider
POSTs and still gets 204 with no page. The two are told apart by a marker the addon's *own* page
sends (`via=page`), not by the `List-Unsubscribe=One-Click` body the spec prescribes. That is
deliberate and the safer way round: a provider that does not follow the spec to the letter would
otherwise be handed an HTML page where it expects 204, and unsubscribing is the one path that may
not become fussy. Anything without the page's marker is treated as a robot and answered exactly
as before.

Six existing tests changed from a GET to the button, including two that draw the brand-isolation
boundary; every assertion they made is still made.

### Said plainly: the per-recipient open counter is a floor where a provider proxies images

Brevo rewrites every image in a campaign onto a cache of its own, the tracking pixel included.
Measured on 18.09.2026: the second fetch of the proxied pixel came back from that cache
(`age: 700`, `cache-control: public, max-age=172800`) even though this addon serves the pixel
with `no-store, no-cache, must-revalidate, max-age=0`. For two days, only the first open per
recipient reaches the counter.

There is nothing here to fix in code. The pixel already forbids caching and the provider ignores
it; `delivery.mail_headers` stops link rewriting on the providers that offer a switch, and
Brevo — as that config already says — offers none, least of all for images.

What was wrong was leaving the reader to guess which figure this touches. It touches **one**: the
raw `opens` column in the recipients table. The **"Opened" figure in the report header is not
affected** — `CampaignStats` counts it as `where('opens', '>', 0)->count()`, messages with at
least one open, which a cache cannot change. So the note sits under that column and nowhere else,
and a test holds it there: a warning next to a sound figure would only cast doubt on it.

## 2.23.2 — 2026-09-19

Two defects in the `text/plain` part of a campaign, both found by opening the outgoing message
on a staging site instead of reading the HTML. Neither had ever failed a test, because no test
had ever asked what the text part contains besides the unsubscribe line.

### Fixed: links in the text part keep their target

`toText()` ran `strip_tags()` over the campaign content, which throws every `href` away. A
sentence that is a link in the HTML became a dead end in the text: measured on 18.09.2026, a
campaign's whole text part carried exactly one URL, the unsubscribe one, while the HTML carried
five. Someone reading the mail as plain text could not follow a single link.

Each link now writes its target next to its text — `im Wissensbereich
(https://adriangoldner.com/wissen)`. Three cases keep the text alone, because the URL would be
noise: a link whose text already is the URL, a `mailto:` whose text already is the address, and
an in-page anchor, which leads nowhere in a text file anyway.

### Fixed: the postal line stands under the text part, too

`ensurePostalLine()` appends the provider identification (§ 5 DDG for German senders) under the
HTML part. Its docblock claimed the text part was "never affected" because the line came from
the mailable. It did not: `marketing::mail.text` was never handed one, and on staging not a
single text part carried an address. `CampaignMail` now resolves the line through
`PostalLineResolver` and passes it to the view, which prints it under the unsubscribe line.

Nothing is invented: with no `marketing.footer.postal_line` configured, no line is written. An
addon cannot make up its operator's address, and a made-up one would be worse than none.

Both are covered in `tests/Feature/CampaignTextPartTest.php`.

### Fixed: the eloquent repositories write the brand themselves

`HasBrand` from statamic-brand-context fills `brand_id` in a `creating` hook, and `brand_id` is
NOT NULL. A muted event dispatcher was therefore not an edge case but a failed insert — and
muting is ordinary: Laravel's own `WithoutModelEvents` on a seeder does exactly that. A host
seeding its shipped lists through `DatabaseSeeder` hit
`NOT NULL constraint failed: marketing_lists.brand_id`, and because the seeder aborted, every
seeder after it never ran.

All three eloquent repositories — lists, templates and campaigns — had it. They now stamp the
brand themselves through one shared `StampsTheBrandItself`. The hook stays; it still serves
every model created outside a repository, and this is simply no longer left to it.

Only on create. An update must never move an existing row to whichever brand happens to be
current: on a multi-brand host that would hand one brand's campaign to another, which is the one
thing brand scoping exists to prevent. Both halves are covered in
`tests/Feature/RepositoriesTest.php`.

## 2.23.1 — 2026-09-18

Two defects a send test on a staging site turned up on the same afternoon. Both had been there
since the features existed, and neither had ever failed a test.

### Fixed: the campaign report counts unsubscribes

The report's **Unsubscribed** figure, and the tab behind it, stood at zero on every campaign of
every installation — while the list page counted the same people correctly. The report counts
unsubscribe events on messages, and an event was only written when the caller named a
`message_id`. No caller ever did: the footer link, the RFC 8058 one-click POST and the preference
center all carry the subscription token and nothing else.

An unsubscribe is now attributed to the last mail that actually left for that subscription, the
one the person was reading when they decided. Failed and pending rows do not count as read; a
subscription that never received anything gets no event, because it did not unsubscribe *through*
anything. A caller that does name a message keeps its word, and the ESP webhook now does name
the one the provider reported. The event's `meta` says which of the two it was
(`attribution: last_sent` or `named`).

Unsubscribes recorded before this version are not backfilled: the events were never written, and
inventing them now would be a guess about the past.

### Fixed: a campaign with an image opens in the editor again

A campaign whose text held an `<img>` could not be opened in the Control Panel: Bard showed
"Invalid content, image button/extension is not enabled" instead of the text. Sending and preview
were fine, only the editor was locked. The field listed the image button but named no asset
container, and without one Bard never loads its image extension.

The editor now takes its container from the new `marketing.editor.asset_container`
(`MARKETING_ASSET_CONTAINER`), also on the settings screen per brand under **Campaign editor**.
Empty means the site's first container by handle, the same default core proposes for a Bard
field. A site with no container at all gets no image button rather than one that cannot be kept.

## 2.23.0 — 2026-09-08

### Fixed: a setting can be reset to its packaged default again

Saving anything in **Settings → Addon Settings** wrote a row for every value on the screen, not
just the changed one, and no value could ever go back to following `config/marketing.php`. Every
setting of the installation was nailed to its value on the day of the first save, and a package
update could no longer move any of them.

The cause was where this addon merged its own config. That happened during the boot phase, and
`brand-context` takes its baseline of the packaged values from an earlier callback — so it read
an empty config and remembered that emptiness. The merge now runs in `register()`, where Laravel
expects it and where it is early enough for the baseline. Only the publishing stays in the boot
phase.

Nothing to do after updating: the settings screen writes the correct rows from the next save on,
and a value already stored at its packaged default is dropped as soon as it is saved again.

### Fixed: an unmigrated install no longer answers HTTP 500

The dashboard, lists, campaigns, sequences and templates screens used to die with `no such
table` when the addon was installed but its migrations had never run. Each now shows an empty
state naming the tables it is missing and saying to run `php artisan migrate`, and writes the
reason to the log. Every screen names only the tables it actually reads.

Under the `flat` storage driver, lists, campaigns and layouts live in YAML and their tables are
never read — the check leaves them out rather than sending you to a migration that would fix
nothing.

## 2.22.0 — 2026-09-07

### Added: 33 values per brand from the Control Panel

The most important of them is the postal address in the footer: a mandatory disclosure under
§ 5 DDG, to be set per brand according to this addon's own config, but until here only settable
through a single `.env` variable for every brand at once. **Settings → Addon Settings** now
carries a section for this addon, with six groups:

- **Sender:** name, address and the postal address for the footer.
- **Sending:** batch size, messages per minute, how long a claim is held, and the sending window
  with its time zone.
- **Sign-ups:** double opt-in, the honeypot field, how long a confirmation stays valid, whether
  the confirmation has to be a POST, and the throttling per list and per mailbox.
- **After sending:** global opt-out on unsubscribe, open and click counting, and the frequency
  cap together with its deferral.
- **Archive:** title, neutral name and the length of the feed.
- **LeadHub:** whether subscribers are tagged, with which prefix, and whether a hard bounce or a
  complaint sets the contact to opt-out.

Only what somebody changed is stored; everything else keeps following
`config/marketing.php`, so that a package update moves the defaults along with it.

Every key that is read at boot stays out: `routes.prefix` and
`archive.enabled`/`archive.prefix` sit in `routes/web.php`, and `integrations.automations`,
`integrations.webhook_manager` and `timeline.enabled` decide a one-time registration out of
`app->booted()` — they would stand there as switches that take effect or do not, depending on the
order the packages load in. `delivery.mail_headers` is a nested map and is named on the page
rather than passed over in silence.

**New permission `manage marketing settings`.** Nobody holds it at first, and until it is
assigned to a role the section stays invisible, including for users who may do everything else in
this addon. Existing permissions are unchanged.

**Requires `goldnead/statamic-brand-context` 1.13 or newer.** Older versions carry the page but
do not apply its values reliably. On an installation with a single brand, the settings of the
addons that registered last were never written onto the config: after a reload the page showed
the stored value while what got read was the package default. On an invoice that meant the
seller details from the package instead of the ones entered, and here it would be the postal
address in the footer. On top of that, up to 1.12 a second save of the same section deleted the
first save's override, without a message. Anyone who set values between 06.09. and this update
should check after updating that they are still there.

### Added: the mail that went out is on the campaign's detail page

Until now the detail page showed nothing but figures about a mail that could be looked at
nowhere. It now fetches the mail from the snapshot layer of `statamic-email-templates`: the start
of a send records the template once, and the detail page hangs it in an iframe.

What is recorded is the template with its placeholders, not a recipient's finished mail — that
one belongs to a person and carries signed links and a tracking pixel. That is why the snapshot
row holds no personal text, and why it needs no retention period and no deletion policy.

The single send records what goes out as well. A campaign does not have to run through the
campaign job: an automation's email node sends the same campaign through `SingleSend` to one
person after another, and that campaign's detail page kept showing figures with no mail beside
them. Through the content hash, ten thousand triggers stay one row. Three edges repaired along
the way: the recorded sender came from the brand rather than from the chain the send really
takes — so the preview's header claimed a sender that never sent; the expression for the
campaign text did not match the Antlers spelling with a modifier and would have lost the text
silently, because the mail itself looks right; and the layer's class name sat in three places as
a string, where a rename would have left one of them standing.

### Changed: a list's detail page is the form

Every change to a list led to a second form on a page of its own. With a collection entry there
is no such break: Save sits top right, Delete in the “…” menu next to it, the three fields in a
white card. The index's edit menu falls away, and the name leads to the page where the editing
happens.

The old page is not merely unhooked but taken down: the route and the controller method are gone,
`Lists/Edit.vue` only creates now. On the first pass it was still standing and merely no longer
linked — which left the same three fields, delete dialog included, in two files, and the next
change would have been forgotten in one of them.

### Added: a sequence's trigger filter offers what is there

A sequence's trigger has an object: a list, a product, a form, a funnel. Until now that was a
free-text field and you had to know the handle and type it out. The cause was here, not in
automations: the trigger options took only the fixed select values from the node schema, never
the dynamic source, and the editor falls back to a text field when the list is empty. It is
resolved through automations' existing `OptionSourceRegistry`, server-side rather than by a call
out of the browser: the options endpoint demands `view automations`, and whoever may edit a
sequence need not be allowed that.

### Fixed: rolling a migration back failed on MySQL

Rolling back `2026_08_16_000001` died on MySQL with “Cannot drop index
'mme_message_id_type_index': needed in a foreign key constraint”. InnoDB keeps exactly one index
for a foreign key, and when the migration created `(message_id, type)`, MySQL removed the index
it had created for the foreign key itself in that same statement. After that the new index is the
only one the foreign key has, and InnoDB will not give it up. The rollback therefore drops the
foreign key first, lets the index go and adds the foreign key back; MySQL then creates its own
index again, and the state afterwards is index for index the one from before. Measured against
MySQL 8.0.46, not assumed.

### Fixed: what another addon returns as options is checked

The option-source resolver lives in another addon, is registered by whoever installed it, and can
be replaced by the host. Nothing checked what it returns. That is exactly how, on 07.09.2026, one
addon over, a single field carrying a boolean instead of a string took all five sections of a
settings page down with it. Only what really is an option gets through now; everything else falls
away, and the field falls back to a text field — the state from before this feature, so
survivable. If the label is missing, the value itself stands there: a handle is worse than a
name, but better than an empty line.

## 2.21.0 — 2026-09-03

### Added: “Add to list” on the LeadHub contact

The action hangs on the selection contract of the LeadHub registry: the option carries the target
URL and the payload, so LeadHub does not have to know what a list is. Four tests cover the abort
branches — no permission, no address, every list already taken, and an unsubscribed person who is
offered again.

### Fixed: 22 findings from the UI sweep

All real, none a false positive.

- **Four icon names that do not exist.** For `archive`, `x-square` was chosen deliberately over
  the obvious default: the action is an unsubscribe, not an archiving.
- **Ten error banners and one notice are now `Alert`**, and the subscriber form sits in a
  `Card`. `data-marketing-form-errors` was kept in all ten places — two test suites hang on it.
- **Four red header buttons moved into the `…` menu.**
- **Two hand-built tables moved onto core's `Table`** — deliberately not `Listing`: they are
  aggregates without search, sorting, selection or pagination.
- `press()` in the test helper now finds `Button` and `DropdownItem`.

## 2.20.0 — 2026-09-02

### Added: sequences as a screen of their own (register K·13)

Marketing → Sequences: a mail series as a list. A trigger (any registered automations trigger,
for instance `payments.paid`, `funnels.completed`, `leadhub.lead_tag_added`), a list as the
source of consent, and steps with an `et_templates` template, an optional subject and a wait
measured from the previous step. New tables `marketing_sequences` and `marketing_sequence_steps`.

**A sequence is a view plus a generator, not a second scheduler.** On save,
`Sequences\SequenceSync` writes exactly the automation you used to build by hand: a trigger node,
per step a `delay` (where a wait is set) and `marketing.send_email` in template mode, wired up in
one line, through `AutomationRepository::save()`. The queue stays `automation_scheduled_jobs`,
and the delivery route stays the marketing path with consent, suppression list, opt-out and
frequency cap.

The node keys are position-fixed (`trigger`, `mail_1`, `delay_2`, `mail_2`, …): a second save
overwrites the graph without losing a run that is asleep in `delay_2`. **Removing a step is
confirmed first**: a save that removes a step somebody is currently waiting on is refused and
names the number of people affected. After the confirmation those runs are ended at once, the
wake-up call is cancelled and the run is closed as `cancelled` with a reason, instead of failing
days later with “Cannot resume — node not found” in a log that nobody on the marketing side
reads. In the automation's activity they therefore appear under “Exited”, not under “Failed”.

Setting a wait to 0 is **not** a removal: `delay_n` falls away, `mail_n` stays, and anyone asleep
in that gap is placed in front of the mail rather than cancelled. Without a confirmation, because
nobody loses a mail.

Sequences need automations on the **`database`** driver. With `flat_file` there is no automation
row for a sequence to point at, and no way to ask who is currently waiting in a flow — every one
of the safeguards above would silently read zero. The screens say so instead (“automations stores
its flows as files, this sequence does not run”), and nothing is written. The
trigger fires *once per person* unless the trigger configuration says otherwise. The
subject is stated explicitly on the node: the step's, otherwise the template's at the time of
saving; without either, the step is refused on save.

The automation carries `created_by = marketing.sequence:<handle>` and a description naming the
sequence. **Marked, not locked**: automations has no write protection for a flow, so the
automation can still be edited over there, and the sequence's next save overwrites that. Both
screens say so. Deleting the sequence switches the automation off and keeps it with its runs.

Without `goldnead/statamic-automations` a sequence can be saved; the list and the editor show
“automations is not installed, this sequence does not run”, and nothing is sent.

New permission `manage marketing sequences`. Reading is `view marketing`.

### Added: an A/B test share on the campaign

A broadcast **is** the campaign, and has been since 1.0: subject, text, list, segment, scheduled
and sent time, counters in the report, A/B through `variant_subject`. There is therefore no
second object. New is the column `ab_share` (0, or 10 to 50 per cent) with a field in the editor
and validation, plus a time-zone note on the scheduling field. **The winner send is not built
yet**: `ab_share` is stored and validated but does not change the send. That is stated on the
field and in the README.

### Changed

`Support\EmailTemplateOptions` is the one place that reads `et_templates` as a select; the
campaign editor and the sequence editor both use it.

## 2.19.0 — 2026-08-29

### Added: this addon's figures appear in Insights

From 1.1.0 `statamic-insights` is no longer a revenue report but the family's reporting layer: an
addon registers what it can count and gets the period, the comparison against the period before,
the chart, the breakdowns and two finished screens in return.

The coupling is optional in **both** directions. Without Insights nothing here is missing;
without this addon only its own group is missing over there. `suggest`, never `require`.

Every figure follows the contract's house rules: **null is not zero** (a rate with no denominator
has no answer and does not print 0 %), `available()` decides existence and never the data, gaps
in a series are filled by Insights rather than by the metric, and a filter a metric does not
understand is ignored rather than fatal.

Six figures: subscribers, growth, list total, open rate, click rate and engagement rate.

### Fixed: six tiles disappeared instead of showing 0

As in leadhub, `available()` answered the brand question here and thereby took half the group off
the screen. On top of that a `catch (Throwable)` swallowed exactly the missing container binding
that is now checked openly — that was the reason the failure stayed quiet. The block is gone
without replacement. The two other `catch` blocks stay: those cover a broken definition file,
which is a different thing.

### Fixed: a figure now counts the active brand only

While the integration was being built, this question got four different answers across the
family, and side by side on one screen that is worse than no answer at all: one tile showed the
revenue of three other brands while the one beside it filtered correctly. The rule now sits once
in `TableMetric::brandScoped()`, as a transcript of `BrandScope::apply()`; here only the column
is named, and the figure, the chart and every breakdown narrow together.

With no brand selected the tile reads **0 and stays where it is**. A reader understands a zero;
a tile that has vanished goes unnoticed.

## 2.18.0 — 2026-08-26

### Added — a sending window in the recipient's own time

A newsletter that arrives at 03:40 reads like a machine. One that arrives at 03:40 **local time**
reads like a machine that does not know where you are — and “at nine” from a German server is
nine in the morning for most people and the middle of the night for the one reader in
Vancouver.

`sending.window.from` / `.to` as whole hours, read in the recipient's time zone:
`marketing_subscriptions.timezone`, then the configuration's, then the application's. **Never
guessed** — a wrong time zone does not fail, it delivers at the wrong hour, and afterwards
nothing says which of the three answers was used.

**Off out of the box.** Both values empty means every hour is allowed, which is exactly what
every installation does today. A window nobody set may not hold post back.

A window across midnight (22 to 6) is understood. The naive check `>= from && < to` reads that as
“never” — a quiet way to stop all sending.

A message is deferred to **the moment the window opens**, not retried hourly: a retry loop would
use up the frequency cap's deferral budget and discard the message before the recipient's
morning had ever arrived. And it does not count towards the cap — “too much post this week” and
“the wrong hour” are different questions.

**On `sync` the window is passed over.** There is no worker there that comes back later. The
first build had the branch in the wrong place: the message was neither deferred nor sent, it
simply vanished — on exactly the kind of installation where nobody notices. Found by the test
that had been written for the opposite case.

## 2.17.0 — 2026-08-26

### Fixed

- **One recipient could receive the same campaign mail twice.** `SendMessageJob` opened with
  `if ($message->status !== 'pending') return;` — a read, then a send, then a write. Two workers
  read before either wrote, both passed, both sent. Reproduced before it was fixed: one message
  row, two mails at the same address, and the row afterwards reads `sent` exactly once, so nothing
  in the data says it happened.

  Two ordinary situations produced it. `marketing:send-scheduled` runs every minute and had no
  overlap protection, so a run lasting longer than a minute stood beside its successor; and any
  worker killed between the send and the status write left the row `pending` for the retry to send
  again. The second needs no concurrency at all — one worker and bad timing.

  The guard is now a claim: `pending → sending` as a single conditional update, and only the winner
  sends.

### Added

- **`sending`**, the state a claimed message holds until it is resolved. It counts as outstanding
  in `scopePending()`, which is load-bearing rather than cosmetic: `maybeFinalize()` marks a
  campaign sent once nothing is pending, and a message in flight that stopped counting would let a
  campaign report itself complete while somebody was still waiting for it. It also has its own
  figure in the report, its own filter and its own label — a state the interface cannot show is a
  state nobody can find.

- **`marketing:release-stale-sends`**, scheduled every five minutes. A claim that cannot be given
  back trades a duplicate mail for a missing one, which is the worse half of the bug: a duplicate
  gets complained about, a missing newsletter does not. Anything held past
  `marketing.sending.claim_lease_minutes` (15) comes back.

  It distinguishes two ways a worker dies, because they need opposite answers. `sent_at` is stamped
  immediately *before* the handover to the transport. A stuck row without it never reached the mail
  server and is delivered again; a stuck row with it did, and is closed without a second copy —
  loudly, because whether it arrived cannot be known from here. A second copy is certain harm, a
  missed mail is possible harm and can be looked into.

- `SendMessageJob::failed()` hands the claim back. Between the claim and the first status write sit
  four lookups that can throw outside any try; a throw there used to strand the row where neither
  the retry nor a fresh campaign run could reach it.

### Changed

- `withoutOverlapping(5)` on the minute schedule and `withoutOverlapping(10)` on the sweeper, with
  the expiry spelled out. Laravel's default is a full day and the lock is released on SIGTERM and
  SIGINT but not on SIGKILL, an OOM kill or a hard reboot — a `schedule:run` killed that way would
  otherwise silence both commands for twenty-four hours without printing a line, the sweeper
  included.

## 2.16.0 — 2026-08-25

### Fixed

- **The Control Panel printed a translation key at a reader.** `ContactSubscriptionsPanel` built its
  status label as `__('marketing::leadhub.status_'.$status)`, and `__()` hands back the key it cannot
  find. A subscription row carrying a status this addon does not know — from an older schema, an
  import, another system — showed the literal string `marketing::leadhub.status_confirmed` in the
  panel. It now falls back to the raw value as a headline: not pretty, but a word rather than a bug
  report addressed to the user.

- **The fallback layout said "Unsubscribe" in English on every site.** The word was hard-coded in
  `EmailTemplate::fallback()`, and in this addon every campaign without its own template renders
  through exactly that layout — so on a German installation it was every campaign. It uses
  `marketing::mail.footer_unsubscribe` now, which was already translated.

## 2.15.0 — 2026-08-24

### Added — the campaign preview changes as you type

Until now it showed the **saved** version, and the interface said as much:
“Save your changes first.” That put it three steps away from what was being
edited — write, save, look.

Now the same pattern as for the layouts: a POST to
`marketing.campaigns.live-preview` renders what is in the form at that moment.
Rendering goes through **the same `CampaignRenderer`** the real send uses; a
second renderer would be a second thing to keep in step, and somebody would find
the first divergence in their inbox.

**Nothing is stored in the process.** The campaign is built from the submitted
values and thrown away after rendering — a test pins that.

The frame keeps `sandbox=""` and only switches from `src` to `srcdoc`: a
srcdoc frame without tokens is the same opaque origin without scripts.
The “Open in new tab” link still points at the saved version.


## 2.14.0 — 2026-08-24

### Fixed — the test send claimed four gates and had one

`CampaignSender::sendTest()` checked the suppression list and nothing else,
while its docblock said “gated like the real thing”. That is the more dangerous
half: whoever reads the sentence stops checking.

Newly checked is **`do_not_contact` on the contact** — the second “never” flag.
The suppression list holds what a provider reported; this flag holds what a
person decided (an unsubscribe with a global opt-out, or a hand in the CRM).
Neither follows from the other. The case that used to get through is the obvious
one: “just a quick look” to a customer who has unsubscribed.

**Deliberately not checked:** subscription status, consent and the frequency
cap. A test send goes to an address the sender types in — usually their own,
which by definition is not on the list. Demanding a subscription would break the
button for exactly what it is there for. The docblock now says so in as many
words, instead of claiming the opposite.


## 2.13.0 — 2026-08-24

### Changed — the provider identification is resolved, not read

2.12.0 read `marketing.footer.postal_line` directly. That is right for one brand
and wrong for six in one process: all six would get the same postal address —
exactly the class of error the sender identity already had.

New: `Contracts\PostalLineResolver`. The shipped implementation
(`Support\ConfiguredPostalLine`) still reads the config; a multi-brand host
binds its own and supplies the line of the current brand.
**For single-brand installations nothing changes.**

## 2.12.0 — 2026-08-24

### Fixed — marketing mail could go out silently without the provider identification

`ensureSelfServiceFooter()` only appends its footer when the template contains
**no** self-service route at all. The shipped fallback layout has an unsubscribe
link — and **no postal address**. Exactly that combination slipped through: a
way out yes, the mandatory disclosure no.

It does not even take a deletion. An `et_templates` entry with the same slug
wins over the marketing template and swaps the layout out silently.

Two changes:

1. **A second net.** If `marketing.footer.postal_line` is set and the rendered
   mail does not contain it, the renderer appends it. Separate from the
   unsubscribe check, because a template can have the link and not the postal
   address.
2. **The fallback says so.** If a template handle does not resolve, that is now
   in the log. Before, “renamed” could not be told apart from “deleted” — and
   neither of them from “everything is fine”.

**Shipped empty.** An addon cannot invent its operator's postal address, and an
invented one would be worse than none. On a host with several brands the value
belongs set per brand.

The `text/plain` version was never affected — there the line comes from the
mailable. What was affected is the rendering almost everybody sees.


## 2.11.0 — 2026-08-22

### Fixed — no more marketing mail without a visible way out

`{{ unsubscribe_url }}` is available to every template, but a template can
forget it. That is exactly what happened: adriangoldner.com's five-part welcome
sequence went out for months without a visible unsubscribe link. The
`List-Unsubscribe` header was there, but not every mail client shows it — and
whoever does not see it has no way out.

The renderer now appends a footer when the finished rendered mail points at no
self-service route. A template that sets the link itself is left untouched.

**Why nobody noticed for so long:** the shipped fallback template carries an
unsubscribe link itself. The gap only appeared where a host brings its own
frame — and there nobody looks into the addon's template any more. That is why
the guarantee now lives in the renderer rather than in a template: it holds for
every custom frame, future ones included.

### Added — leaving a single sequence

`sequence_unsubscribe_url` is available when the mail comes out of an
automation. The route to it is known by `goldnead/statamic-automations`, not by
this addon; without that package the value stays empty and the footer carries
only the full unsubscribe.

**In the footer, leaving the sequence comes before the full unsubscribe.** That
is not cosmetic: somebody who wants to be rid of a welcome sequence rarely wants
to be rid of the newsletter. With the full unsubscribe first, somebody clicks it
because it is the first one — and is then gone entirely.

### Changed

`SingleSend::send()` and `sendTemplate()` take an optional
`$sequenceUuid`. It sits at the end of the signature so that existing calls stay
unchanged.

## 2.10.0 — 2026-08-15

### Added — three charts, each for one question

**When is it read?** The campaign report gains, on its overview, a curve of
opens and clicks over the time since the send, bucketed hourly and, from around
three days of reading, daily.

**Is it getting better or worse?** The marketing dashboard shows the open and
click rate of the last twelve sent campaigns in send order. The rates come
unchanged from `CampaignStats` — the same figure that stands on the campaign
page.

**Is the list growing?** Sign-ups against unsubscribes per week over twelve
weeks. A quiet week is a zero in the series, not a missing week.

All drawn by hand, no new dependency; the Control Panel's CSP does not allow a
script from a CDN anyway. Every chart carries a textual equivalent for everyone
who cannot see it.

### Added — the dashboard no longer queries campaign by campaign

`CampaignStats::forCampaigns()` delivers the figures for any number of
campaigns in **two** queries. Before, a loop ran around six queries per
campaign: 55 for the overview's five rows already, and 132 for the twelve of the
new series. Measured and pinned: the dashboard page stays at the same number of
queries whether it shows two, twelve or fifty campaigns.

Both routes build their result through the same method, so that “open rate” is
defined exactly once in this addon. A test holds the two against each other.

### Fixed — what the curve claimed at first

All of it from the critic round, and all of it the same error in different
clothes: the chart said something other than it meant.

- **The prefetch block flattened the scale.** Apple's proxy fetches the tracking
  pixel for roughly half of all delivered messages within **one** hour, while
  the reading spreads over ten and more. On a shared axis the highest human hour
  came out at a tenth, typical ones at two to three per cent — three to five
  pixels, and the difference between hour 4 and hour 7 was one of them. The axis
  now measures against the human maximum, the prefetch bar hits the ceiling, and
  **that is precisely the statement**; its true value stands beside it. The old
  rendering was honest too, merely unreadable, and readability was the question.
- **Two meanings of “open” on one board.** The tile counts messages with at
  least one open, the bars count the events. Somebody who opens a mail five
  times stood there as 1 and as 5, a hundred pixels apart, without a word. The
  tiles stay as they are; the chart now says what it counts.
- **Old campaigns were drawn as pure humans.** The `machine` column defaults to
  `false`, so every open recorded before it was introduced is “a human” — the
  delivery-time spike of every archived campaign stood green in a chart whose
  entire purpose is that separation. A sentence now says so, but only where no
  prefetch was ever recorded for that campaign: a campaign sent shortly before
  the migration keeps collecting opens afterwards, and those carry the marking.
  A warning above an orange bar would be worse than none.
- **A single straggler tipped the curve onto the daily grid for good.** The unit
  came from the very last event; a click half a year later turned three days of
  reading into three bars out of 90. Reopening weeks later is everyday, so
  `n = 1` took the curve's resolution away. Now the mass of the events decides,
  not the outlier.
- A bar below roughly 0.7 per cent of the axis renders subpixel and was
  therefore invisible, while the promise was that a non-empty period is
  recognisable as one. Non-zero now has a minimum height.
- The most recent bar of the engagement series is systematically too low,
  because a campaign sent yesterday has not collected its opens yet. A sentence
  says so when the most recent one is less than 48 hours old.
- Both counting charts now name the height of their axis in words. Without that,
  a single import of five hundred addresses turns a year of organic growth into
  hairlines without anyone noticing.

### Fixed — guards that did not guard

- The translation guard only saw keys with a quotation mark directly after
  `__(`. Four keys came out of a ternary and were never checked — the axis
  labels, of all things. It now reads the whole call.
- A test promised “identical arrays” and compared with `==`. Now `toBe`.
- A test was called “the whole page within a fixed budget” but measured with a
  single list, while the dashboard still queries per list. It is now called what
  it does.

### Docs — daylight saving is not a problem here, and that is now pinned

In autumn both real two-o'clock hours fall into the same bar and are printed
once; nothing is lost, nothing counts twice. A test on `Europe/Berlin` pins it,
so that it stays harmless.

## 2.9.0 — 2026-08-15

### Added — the campaign report

The campaign page showed a handful of tiles and a flat list of recipients. What
happened with a campaign and **to whom** stood nowhere: the only read query on
`marketing_message_events` in the whole addon was the unsubscribe count.

Now five tabs, each with the people behind them:

- **Overview** — figures, A/B variants and a timeline from scheduled to the last
  activity. A station that did not happen is missing rather than standing there
  empty.
- **Deliverability** — filterable by status. For a failed send the reason is now
  shown; the column had been in the database all along and was never
  displayed.
- **Opens** — who, when first, how often, and how much of it was a machine.
- **Clicks** — who, when, which link, plus the breakdown per link.
- **Unsubscribes** — who and when.

Every row links to the LeadHub contact where there is one, and never creates
one. Per tab a CSV export of the same selection, streamed and bound to
`manage marketing campaigns`.

**A click counts as a human**, and it had to: under Apple's Mail Privacy
Protection the proxy fetches the tracking pixel for every delivered message, so
the only recorded open is the machine's. Counting opens alone reported “read by
nobody” for a campaign somebody had clicked through — while the note directly
below says that exactly that click proves a human. For the same reason the opens
tab now lists by `first_opened_at` instead of by the counter: somebody who
blocks images and clicks has `opens = 0` and was missing from a tab whose first
column is that timestamp.

The old figures from `CampaignStats` stay unchanged, so that every comparison
with an earlier campaign stays valid. The new ones stand beside them, under
their own names.

### Fixed — the campaign page answered 500 on every default installation

`marketing.archive.show` is only registered when the archive is switched on, and
it ships **off**. The page built the link unconditionally all the same:
`RouteNotFoundException`, so a 500 instead of a missing link — ever since the
archive has existed.

It stayed invisible because the test setup switches the archive on for the
**entire** suite. No test ever entered the shipped configuration. There is now a
suite of its own for that, `ShippedDefaults`; without the fix six of its seven
tests fall over.

### Fixed — small things that mislead a reader

- The timeline could contradict itself. “Sending started” is the only derived
  station (nothing records the start of a send), and with messages written after
  the fact it read “Sent 12 August, sending started 15 August”. The station is
  now dropped instead of printing an impossible order.
- The CSV export neutralises a leading formula. The name fields come from the
  public sign-up form, so a stranger chooses their content, and Excel executes a
  cell beginning with `=` when opening it — on the machine of the person who
  holds the export permission.
- The note about machine opens is on every tab that shows an open count, and on
  no empty one.
- An empty tab: one message instead of two. And a campaign without a date no
  longer carries a lonely separator dot behind the subject.

## 2.8.0 — 2026-08-15

### Added — every mail now stands on the contact

The contact page answers “who is this and what is going on with this person”.
What that person had received from us was not in it until now: the facts lay
complete in `marketing_messages`, sorted by message, which is exactly where
nobody looks who is looking at a person.

Sent, opened, clicked, bounced, complained: each of them now writes an entry
onto the recipient's LeadHub timeline, with subject, campaign and list as
readable lines rather than as a payload dump.

Two properties carry the whole thing, and neither concerns the good case:

- **A tracking pixel may not create a CRM record.** For an address without a
  contact nothing is written, and nothing is created either.
- **Nothing on this path may turn a delivered mail into an error.** The path
  hangs on the send path and on two public tracking endpoints; it catches
  everything and logs at a throttled rate.

Switchable off through `marketing.timeline.enabled`, restrictable to individual
types through `marketing.timeline.types` — fifty thousand recipients and one
line on the contact per open is a legitimate reason not to want this.

### Added — opens made by a machine are now called that

Apple Mail prefetches the tracking pixel for every delivered message, read or
not; security gateways like Mimecast or Proofpoint do the same. Booked as
reading, that says somebody looked at a mail nobody opened.

It cannot be told apart exactly — Apple's Mail Privacy Protection is built to be
indistinguishable. `Support\MachineOpen` is therefore a heuristic, and the
direction of its doubt is the decision: an unknown client counts as a human.
Recording a real reader as a machine is the error that makes the whole thing
worse than nothing at all.

Deliberately not counted as a machine: Gmail's image proxy. It loads on the
actual open, so its request *is* a reading.

- **The counters stay as they were.** `opens` still counts everything. The
  report compares this campaign with every earlier one; silently redefining
  “opens” here would look like a collapse that never happened.
- **What is stored is the answer, not the material.** No user agent, no IP —
  the `machine` column on `marketing_message_events` and nothing else.
- New event `MessageOpenedByHuman`: behind a scanning mailbox the first open is
  practically always the machine's, `MessageOpened` has fired by then and does
  not fire again. Without the second event the contact would say “prefetched”
  for ever and never once that the person read it.

### Fixed

- The preview in the template editor now uses a named token instead of
  `bg-white`, so that the frame does not flash white in the dark CP.

## 2.7.2 — 2026-08-14

### Docs — `| default:` does not rescue a greeting without a first name

In its comment on the welcome series, 2.7.1 claimed that a `default:` with
quotation marks catches a missing first name. Measured against the running
renderer: `{{ leer | default:'du' }}` comes out empty, with and without
quotation marks, while `{{ vorhanden | default:'x' }}` delivers the value — so
the modifier does run, it merely does not treat an empty string as missing.

What does hold: `{{ first_name or "du" }}` or an `{{ if first_name }}` block.
The note is now in the README as well, because it concerns every campaign and
not only the template: on the send path `first_name` is empty, and the neutral
word from `archive.neutral_name` applies to the archive page alone.

## 2.7.1 — 2026-08-14

### Fixed — the shipped welcome series built the very defect this addon warns about

The catalogue template `marketing_welcome_series` hung two marketing mails on
the domain-neutral `send_email` from `statamic-automations`: no consent, no
suppression list, no opt-out, no frequency cap, no unsubscribe link, no provider
identification. Two directories further along, in `docs/sequences.md`, it has
said since 1.12.0 that exactly this does not work.

A template is the route somebody takes first. Whoever took it built the error
with a clear conscience, because they had used the manufacturer's template —
twice it came about that way.

Now `marketing.send_email` in **campaign mode**, with the campaign left empty:
the catalogue cannot name a campaign that does not yet exist on the target
system, so the site picks it. The automation arrives switched off anyway, and a
node without a campaign says so when “Test” is pressed, instead of sending
unchecked and in silence. Template mode would be the shorter route and is,
measured, the worse one: there the renderer gets a campaign with an empty
`content`, and the `text/plain` part is built from exactly that field.

Along with it, re-entry `ignore` (there is only one welcome) and labels on the
two mail nodes. The English placeholder texts are gone with the nodes; a
campaign brings its own text.

The unsubscribe alert and the “campaign sent” message stay on the neutral node
and go to an admin address. That is what it is there for — and since
`statamic-automations` 2.4.0 it refuses the other case on its own.

## 2.7.0 — 2026-08-14

Out of Adrian's question why there are two kinds of “template” and what the
FamilyStack mails are doing in a campaign's template field.

### Fixed — a campaign could throw its own text away in silence

The field was called “Template” and the list below it held two kinds of thing:
the **envelopes** a campaign is sent in, and the **finished mails** with their
own subject and text from the email-templates addon.

Choosing the second made it the campaign's *layout*. A finished mail has no
`{{ content }}` hole, though — so the campaign text was not inserted but
dropped. Written, sent, and arrived in no mailbox. No error, no message.

Those are two questions, so there are now two controls: **“what this campaign
sends”** (its own text / a finished mail) and, depending on the answer, either a
**layout** or an **email template** below it. The same field is still stored —
the send path, the API and every existing campaign are untouched.

On top of that the editor now says, **before** anything goes out, when the
chosen layout outputs the text nowhere.

### Changed — “templates” in marketing are now called “layouts”

One word for two things was half the confusion. What sits under Marketing is the
envelope: header, footer, colours, the hole for the text. The finished mail with
its own subject is still called an email template and has its own menu entry.

### Added — the campaign text is written, not typed

The content sat in a textarea full of `<p>` tags. That is not writing, and it is
not what this Control Panel asks for anywhere else: an email template is edited
in Bard, and a campaign is the same kind of text from the same person. Now the
same editor, with the same buttons.

**The column does not change.** `save_html` is on, the field hands out an HTML
string and takes one in; `campaigns.content` still holds exactly what it held
before. A campaign from the API, from an import or from before this release
opens in the editor and saves back out — without a migration and without a
home-made converter. A test pins the round trip, Antlers placeholders included:
a broken greeting goes to the whole list.


## 2.6.1 — 2026-08-14

### Fixed — the preview knew a different list of placeholders than the send

2.6.0 gave the preview a hand-written list of variables. It was wrong in both
directions on the day it was written: it offered `list_name`, which no send has
ever supplied, and it lacked `preheader`, `campaign.*` and `list.*`, which every
send supplies.

Noticed on Adrian's FamilyStack layout: its hidden preheader line uses
`{{ preheader }}` and stayed empty in the preview although it is filled in
production. The other direction is the more expensive one — a placeholder that
looks fine in the preview and arrives in the mailbox as a gap.

The preview now asks `CampaignRenderer::archiveVariables()`, that is the
renderer's own depersonalised list of variables. The two can no longer drift
apart, and a test compares them key by key.

### Added — the list of placeholders is in the editor, and typos show up

Below the code, expandable, is which placeholders exist. Plus a third finding:
**a placeholder nobody fills** is named as a warning. Antlers resolves an
unknown variable to the empty string — `{{ list_name }}`
stays silently empty, in the preview as in the mailbox, and the only symptom is
a gap where a word should be.

Deliberately restrained: anything that is not a plain `{{ name }}` or
`{{ name.unter }}` is left untouched. Antlers conditions, tags and
`noparse` live in the same braces, and a warning that fires on correct markup is
the route by which warnings stop being read.

## 2.6.0 — 2026-08-14

Both from Adrian's questions while walking through the hub.

### Added — a person's lists are on their LeadHub contact page

The two addons had long been married under the surface: a sign-up resolves to a
LeadHub contact, a campaign's audience comes from LeadHub segments, and
LeadHub's `do_not_contact` is what an unsubscribe sets. None of it was visible.
The contact page showed tags, tasks and a history and said not a word about the
newsletter the person has been receiving for a year.

Contributed from this side through LeadHub's new panel registry (leadhub 2.2.0),
not read from over there: marketing depends on leadhub, leadhub on nobody, and
turning that around for one panel would have made an optional sibling a hard
dependency of the CRM. On an older leadhub the panel is missing and nothing
else — the check is `method_exists`, not a version
number.

The lookup runs on the normalised address and not on `contact_uuid`: the UUID is
only there once a sign-up has been confirmed and synchronised, and an
unconfirmed sign-up is exactly what this page gets opened for.

### Added — the template editor shows what it builds

A template is the envelope, not the letter: header, footer, colours and the hole
the content goes into. It was edited as a wall of HTML in a text field, and the
only way to see the result was to save, write a campaign and send yourself a
test — three steps away from what you are changing.

Now: code on the left with syntax highlighting (`CodeEditor`), the rendered
preview on the right, switchable between desktop and phone width. Rendering goes
through the same Antlers parser as the real send (`Services\TemplatePreview`) —
a preview through a second engine would be a second implementation to keep in
step, and the first divergence would be sitting in somebody's
inbox.

Plus two findings while you type:

- **This template outputs `{{ content }}` nowhere.** An error. A campaign using
  it arrives empty: written, sent, and every recipient gets the frame around
  nothing. That is not something you should learn from a subscriber's
  reply.
- **This template has no unsubscribe link.** A warning, not an error: the same
  template is legitimate for transactional mail, where there is nothing to
  unsubscribe from.

What is detected is `{{ name }}` with any amount of whitespace, not the bare
word — otherwise somebody would be told a correct template is broken, and that
is the route by which a warning stops being read.

The preview sits in an `<iframe sandbox="">` that permits nothing. A template is
arbitrary HTML somebody pasted in; a `<script>` in it does nothing in a mail
client and would run here in the Control Panel under the session of the person
editing. The same rule as for the campaign preview, and
`tests/js/preview-sandbox.test.js` now holds both to it.


## 2.5.1 — 2026-08-14
### Security

- **2.5.0 closed the membership oracle for repeated attempts and left it open for a single
  one.** The already-subscribed path charged the recipient throttle and stopped there, so it
  never reached the suppression gate, the brand's sender identity or the transport. The moment
  the installation could not send, an ordinary address answered `unavailable` while a
  subscribed one still answered `sent` — one request, deterministic, no timing needed, and in
  exactly the failure state `unavailable` exists for. Found by a critic run against the built
  code a few hours after 2.5.0, measured rather than argued.

  `coverForSilentPath()` now reaches the same verdict the real send would reach, by every route
  that does not require putting a message on the wire: it charges the throttle, asks the
  suppression gate (discarding the answer, keeping only whether the gate replied at all), and
  resolves the brand's sender identity. `ConfirmationThrottleTest` runs the comparison with each
  of those broken, with the subscribed address probed FIRST — the order that helps an attacker
  most — instead of only in the good case.

- **New `Sending\TransportHealth`.** Whether a relay will take a message cannot be asked
  without giving it one, and the silent path has none, so a failed send is remembered for sixty
  seconds and the silent path reads it. It changes only what the cover path answers, never what
  a real sign-up is told, and it expires on its own so that a relay refusing one recipient does
  not declare the installation broken for long.

### Known limits

Both of these close with the same change — queueing the confirmation send, so that no response
knows a delivery outcome at all — and both are stated rather than papered over.

- **Timing still distinguishes a real send from a withheld one.** The mailable is built and
  handed to SMTP inline, so a request that sent one pays a round trip and a request that did
  not does not.

- **A dead relay is mirrored with a one-minute memory, not perfectly.** Once the installation
  has hit the failure once, both paths answer alike. The first request after a quiet window
  still slips: probe a subscribed address before any real send has failed, then a control
  address, and the pair separates them. The other three reasons for `unavailable` — no usable
  counter, an unreachable suppression gate, a half-declared sender identity — are mirrored
  unconditionally, because all three can be asked without sending anything.


## 2.5.0 — 2026-08-14
### Changed — BREAKING for anything that read the sign-up response

- **A sign-up is told whether a confirmation mail is actually coming.** 2.4.0 made a withheld
  mail byte-identical to a sent one and called that a feature, because a difference could be
  used to ask whether an address is on a list. The reasoning was right about the danger and
  wrong about the price: on 13.08.2026 a real sign-up on gldnr.studio got "check your inbox"
  while the recipient throttle held the mail back. The person is still `pending`, never got
  anything, and the only trace was one line in a log nobody watches. The likeliest next move
  for somebody in that position is to sign up again — which trips the same throttle. The state
  is self-reinforcing and invisible from the outside.

  `SubscriptionService::subscribe()` now hands back a `Sending\ConfirmationResult` on the
  returned model (`$subscription->confirmation`, a declared property, never an attribute and
  never persisted), and both the public form endpoint and any host API report it:

  | value | meaning |
  | --- | --- |
  | `sent` | a confirmation is on its way — and the cover for the two silent cases below |
  | `throttled` | none right now, this MAILBOX was asked recently; `retry_after_minutes` says how long the window is |
  | `unavailable` | none right now, this INSTALLATION could not send one |

  The line between them is one question: would knowing it tell a stranger something about the
  PERSON? "Already subscribed" and "suppressed" would, so both keep answering `sent`.
  "Somebody asked for this mailbox in the last hour" would not — it is a statement about a
  moment in time, and the person who most often triggers it is the visitor themselves.

- **The recipient budget is charged before the suppression gate, and on the already-subscribed
  path too.** Both of those paths send nothing and say nothing, and until now both cost
  nothing either — so two submissions separated them from an ordinary address, which answers
  `sent` and then `throttled`. Making the cover story cost the same is what keeps it a cover
  story. It also closes a smaller hole on its own: a suppressed address could be pushed
  through the endpoint without limit.


- **`status` is gone from the sign-up response**, in the JSON envelope (`data.status`) and in
  the session flash. It was `subscribed` against `pending` — the membership question, answered
  for free at an endpoint anybody may post to, in a field nobody had asked for. The envelope
  now carries `data.confirmation` and optionally `data.retry_after_minutes`. A host that
  rendered `session('marketing.subscribed')` still gets a string; it now reads `sent`,
  `throttled` or `unavailable`.

### Known limit

- **Timing still distinguishes a real send from a withheld one.** The mailable is built and
  handed to SMTP inline, so a request that sent one pays a round trip and a request that did
  not does not. That channel predates this release and is unchanged by it; closing it means
  queueing the confirmation, which changes how every install delivers this mail. Stated here
  rather than papered over.


## 2.4.1 — 2026-08-13
### Fixed

- **A relay that refuses the recipient answered the sign-up form with a 500.** `BrandMailer` reports
  a broken brand identity by returning `false`, and `sendConfirmationMail()` was written around that
  — but the transport does not return, it THROWS. An address that passes `email:rfc,filter` and
  every check this addon makes can still be rejected at RCPT time (`501 5.1.3 … not a valid
  RFC-5322 address`), and Symfony's SMTP client raised that straight out through the public
  endpoint, after the pending row had already been written.

  Found by pointing the live endpoint at `x@example.invalid`, not in review. The send is wrapped
  and reported now, which is what the comment above it already promised: somebody who typed their
  address into a form gets an answer, and the delivery problem goes to whoever reads the logs.


## 2.4.0 — 2026-08-13
### Security

- **The sign-up endpoint could be used to send mail at somebody else.** Nothing in the stack
  limited confirmation mail per RECIPIENT. A host throttles per client IP and an API throttles per
  brand or per token; none of them can see that every one of those requests names the same victim.
  With a public form in front and a verified sending domain behind, the effective ceiling on one
  mailbox was however fast the endpoint would answer — from an address whose reputation belongs to
  the sender, not the attacker.

  `SubscriptionService::sendConfirmationMail()` now charges every confirmation against the
  recipient's own budget: one per list per hour, five per mailbox per day, both configurable under
  `subscriptions.confirmation_throttle`. It is the only limit here keyed on the recipient, and it
  sits at the send rather than at an endpoint, so every route into a confirmation mail passes it.

  The identity it counts by is new (`Support\DeliveryIdentity`) and deliberately more aggressive
  than `EmailNormalizer`: it folds case, subaddress tags (`opfer+1@`), dots on Gmail, the
  `googlemail.com` alias and NFKC compatibility forms, because all of those reach one inbox and a
  limit keyed on the address as typed is bypassed by a two-character edit. The consent identity is
  unchanged — merging addresses there would merge people's decisions.

  A withheld mail is silent: same status, same body, same redirect as a sent one, so the limit
  cannot be turned into a way of asking whether an address is on a list. The pending subscription
  is kept, so a real subscriber is delayed rather than lost. If the cache cannot count, nothing is
  sent — a rate limiter on a store that persists nothing counts to zero forever and permits
  everything.

- **The double-opt-in token came back to life after an unsubscribe, and never rotated.** One
  `token` column served confirm, unsubscribe and the preference centre alike. It was written once
  and never changed, and `confirmByToken()` refused a row that was already subscribed while saying
  nothing about one that had unsubscribed. A confirmation link from any time in the past — still in
  a mailbox, a backup, or a link scanner's history — therefore put a person who had left back onto
  the list, without any act of theirs and with no new consent record to point at. The same value is
  printed in the footer of every campaign, so it is also the most widely copied string the system
  owns.

  The confirmation link now has a column of its own (`confirmation_token`, NOT NULL and unique),
  rotated with every confirmation mail and spent on first use through a conditional UPDATE, so two
  simultaneous clicks confirm once. It expires after `subscriptions.confirmation_ttl_hours` (7 days
  by default, 0 to disable), and it is refused for any row that is not pending. `token` keeps its
  old meaning and its old value, so unsubscribe and preference links in campaigns already sent are
  untouched.

- **Opening the confirmation link is no longer the same as agreeing to it.** Mail gateways, virus
  scanners and messenger previews fetch every URL in an incoming message, and each of those fetches
  used to grant the consent — producing subscriptions nobody had agreed to, stamped with a time and
  an address that look exactly like a real confirmation. `GET /confirm/{token}` now renders a page
  with a button and changes nothing; `POST` performs it. Set
  `subscriptions.confirm_requires_post=false` to restore the one-click flow, and the problem with
  it.

### Also fixed, found reviewing the above

- **The limit refuses to run on a cache store that cannot count.** A rate limiter is only a limit
  where `increment()` is one atomic step. The file driver — Laravel's own default — reads, adds and
  writes back in three, so parallel sign-ups all read the same number and all pass, and it reports
  success whether or not the write landed. `subscriptions.confirmation_throttle.store` names the
  store; anything outside the known-atomic set withholds every confirmation mail and says so in the
  log, rather than being trusted on the assumption that production is on Redis.

- **A cache that is unreachable throws rather than answering zero**, which made an outage a 500 on
  the public endpoint. Caught, reported, mail withheld.

- **Re-arming a dead link through the sign-up form.** `confirmByToken()` refuses a link whose row is
  not pending — and `status` is writable by anyone who can type an address into a public form.
  Posting the address of a row that had unsubscribed flipped it back to `pending` while the
  withheld mail returned before the token would have been rotated, so the old link was live again.
  Reviving a row that had ended now clears `confirmation_sent_at` and `confirmation_used_at` in the
  same write. A row that was already pending keeps its link untouched, or submitting a stranger's
  address would be a way to break their sign-up.

- **`"opfer"@example.com` was a second bucket for the same inbox.** A quoted local part passes
  validation, is unquoted by the receiving server, and hashed differently — a free doubling of both
  tiers for two characters. Unquoted and unescaped in `DeliveryIdentity` now.

- **Two simultaneous sign-ups for one address 500'd.** `subscribe()` selects and then inserts, and a
  double-click lands in the gap: the loser hit the consent unique and got an unhandled exception on
  an anonymous endpoint. The violation is caught and the winner's row returned.

- **An address with an RFC comment 500'd at send.** `jemand(kommentar)@example.com` passes the
  default `email` rule and makes `Symfony\Component\Mime\Address` throw as the message reaches the
  transport, well past anything that could catch it. The public endpoint validates
  `email:rfc,filter`.

### Known and deliberate

The withheld mail is indistinguishable in status and body, but not in timing: the confirmation is
built and sent inline, so a request that sent one is measurably slower than one that did not.
Closing that means queueing the send, which changes how every install delivers this mail, so it is
named rather than quietly half-fixed.

`per_mailbox` bounds one mailbox across all lists, which means an attacker can also spend somebody
else's daily budget and delay their genuine sign-up. That is inherent to any per-recipient limit;
the alternative is no bound at all.

### Upgrading

One migration adds three columns to `marketing_subscriptions` and backfills them. Pending and
subscribed rows keep a working link — a confirmation mail sent minutes before the upgrade still
resolves. Rows that had unsubscribed, bounced or complained get a value that has never been
anywhere, which is the point: every confirmation link previously issued to an address that has
since left stops working at that line.


## 2.3.1 — 2026-08-13
### Fixed

- **Blade escaped the `text/plain` part.** `{{ }}` runs `e()` whatever the output is for, so a
  campaign whose body says "Musik & Chor" arrived as "Musik &amp; Chor" in the text alternative —
  and `toText()` had decoded those entities on the line before, deliberately. There is no HTML to
  escape into in a text part. `{!! !!}` now, with a test.


## 2.3.0 — 2026-08-13
### Fixed

- **The text part of a campaign carried the wrong unsubscribe link, in the wrong language.**
  `CampaignRenderer::toText()` appended the FOOTER link, which resolves to the preference centre
  wherever that sibling is installed — a page of checkboxes on which one click unsubscribes nobody.
  A reader of the `text/plain` alternative was therefore offered no way out that works by itself,
  while the HTML part next to it had one. And because the line was built at render time, `__()`
  answered in the application locale: a German campaign on a host with `APP_LOCALE=en` said
  "Unsubscribe".

  The line now lives in the mailable's text view (`marketing::mail.text`), which a Mailable renders
  inside the recipient's locale, and it carries `one_click_unsubscribe_url` — the same address the
  RFC 8058 `List-Unsubscribe` header uses. New translation key `marketing::public.unsubscribe_text`.
  `RenderedMail->text` is now the content alone; a host that renders it itself keeps exactly what it
  had, minus a line it did not choose.

- **Click tracking rewrote every `href`, not only links.** The regex matched any `href` in the
  document, so a `<link rel="stylesheet" href="https://fonts.googleapis.com/…">` in the head of a
  real template went through the signed click redirect — measured on 13.08.2026 on a live newsletter
  layout. Every mail client that loaded the web font counted a click on a campaign nobody had
  clicked, so the click rate measured the readers' font settings; and the typography of the mail
  depended on a signed redirect surviving whatever a provider appends to it. Anchors only now, with
  their other attributes preserved.


## 2.2.0 — 2026-08-12
### Fixed

- **A brand that named a mailer or a from-name but no from-address kept sending**, over the brand's
  own transport with the host-wide From. That is exactly the pair a relay verifying sending domains per account
  refuses — or delivers under whichever identity the account does own, which is another brand's.
  2.1.0 chose to warn and send anyway, on the grounds that a loud rejection beats a quiet
  mis-delivery; the three sibling addons chose to refuse, which beats both. **It now refuses**: no
  mail, an error line naming the brand and the setting, and the subscription stays `pending` so a
  second attempt can rescue it once the brand row is fixed. A mailer name that `config/mail.php`
  does not define is refused the same way, at resolution rather than at the send.

- **`BrandMailer` still worked through `Config::set('marketing.from.*')` with a `finally`.** It held
  only as long as every mailable read `marketing.from.*` and nothing else ever put a From on the
  message — a rule enforced by nothing. The identity is now applied as values on the message.
  `ConfirmSubscriptionMail` and `CampaignMail` only fill a From that is not already there.

### Changed

- **A campaign's `from_email` no longer beats the brand's own address.** The two sibling packages
  disagreed about this: the `send_email` node in `statamic-automations` let the brand win, this
  package let the campaign win. One of them had to be wrong, and it was the one that could put a
  brand's transport behind an address it does not own — the address and the transport are one pair,
  and only the brand row knows which addresses the relay account behind that transport owns. A
  per-campaign address can be checked by nobody until the provider sees it, at which point the
  fan-out has already started.

  **Where no brand declares an address — every single-brand install — nothing changes**, and the
  campaign's `from_email` applies exactly as before. Where one does, the dropped value is written to
  the log once per pair per window, and the Control Panel field now says so instead of promising
  "Defaults to the site sender". `reply_to` is untouched and still per campaign, which is the field
  that decides where an answer lands.

- **The five sender-identity classes moved to `goldnead/statamic-brand-context` 1.8.0**, which is
  now required at `^1.8`. They were four byte-identical copies with four namespaces, and they had
  already begun to drift — see the fix above. `Goldnead\Marketing\Contracts\SenderIdentityResolver`
  stays as the per-package extension point (it extends the brand-context contract), as does
  `Sending\BrandMailer`, which keeps `marketing.sending.mailer` as the default transport below the
  brand. `Sending\SenderIdentity` is gone from this namespace; use
  `Goldnead\BrandContext\Sending\SenderIdentity`, and build it with `::of()` rather than `new`.

- `BrandMailer::send()` takes a recipient name (`send($brandId, $to, $toName, $mailable)`) and
  returns whether the mail went out, matching the sibling packages.

## 2.1.0 — 2026-08-12

### Fixed — every brand now sends as itself, not as whoever the config named

Four send paths — the campaign fan-out (`SendMessageJob`), the single send
(`SingleSend`, which is also how the automations node sends), the CP test send
and the double opt-in confirmation — each read `config('marketing.sending.mailer')`
directly. That value is global. In a multi-brand install every brand therefore
sent over the same transport, and with the same `marketing.from.*` sender.

This is not cosmetic. A relay that verifies sending domains per account
(Scaleway TEM, Postmark, SES with a verified identity) refuses a From it does
not own, or replaces it with one it does. Measured on 12.08.2026 in the hub this
addon runs in: the double opt-in confirmation for **chorgesucht's** newsletter
went out through the **FamilyStack** Scaleway project, and arrived under
FamilyStack's sender. A reader who asked one organisation for its newsletter got
a confirmation from another one.

The transport and the From now come from one place, together, per brand:

```php
$brand->update(['settings' => ['mail' => [
    'from_address' => 'noreply@chorgesucht.de',
    'from_name'    => 'chorgesucht.de',        // defaults to the brand name
    'mailer'       => 'scaleway_chorgesucht',  // a mailer from config/mail.php
    'locale'       => 'de',                    // the language its mail is in
]]]);
```

The credentials stay in `config/mail.php` and the environment. Putting SMTP
usernames and passwords into `settings` would carry them into the database,
every backup and every CP export.

**`locale` is part of the identity** because the subject line is. A German
brand on an English installation was sending "Please confirm your subscription
to …", which is the same defect wearing different clothes: the mail did not
sound like the sender it claimed to be. The locale travels on the mailable
(`Mailable::locale()`), so the application's own locale is untouched.

### Added — `SenderIdentityResolver`, the extension point

```php
$this->app->bind(
    \Goldnead\Marketing\Contracts\SenderIdentityResolver::class,
    MyOwnResolver::class,   // resolve(?int $brandId): SenderIdentity
);
```

The bundled `BrandSenderIdentity` reads `brands.settings.mail`. A host that
keeps sender identities elsewhere replaces it without the addon knowing
anything about the host — which is the point: the hub that found this bug has
its own `BrandMail`, and the addon must not depend on it.

### Nothing changes for a single-brand install

A brand with no `settings.mail` — which is every brand until somebody fills one
in — resolves to `marketing.sending.mailer`, `marketing.from.*` and the
application locale. Byte for byte the previous behaviour, including when the
brands table is missing, the brand row is gone, or a queue worker has no brand
in context: all three mean "use the configured identity" rather than "fail".

`BrandMailer` scopes its config overrides and restores them in a `finally`. A
queue worker sends for more than one brand in one process, and a throwing send
must not leave the next brand's mail holding the previous brand's From.

Deliberately **not** scoped: `mail.from.*`. Laravel's `MailManager` reads it the
first time a mailer name is resolved and burns it into the cached instance
(`alwaysFrom`), so an override there outlives the window it was set in — the
first brand to send would leave its address standing for every later message
through that transport that sets no From of its own. Only `marketing.from.*` is
touched, which both mailables read first anyway. A test pins this.

### Two things worth knowing before you configure a brand

**A campaign's own `from_email` still wins** over the brand identity. Explicit
configuration beats a default, and now that the transport is the brand's, a
foreign address fails at the relay instead of being silently replaced — a
visible error rather than a quiet one. Leave the field empty unless you mean it.

**A brand that names a `mailer` but no `from_address`** gets its own transport
with the host-wide From, and a warning in the log (once per brand per process).
That pair is what has to agree; splitting it is the same incident with the
halves swapped. The other direction — an address without a mailer — is the
ordinary case for the brand the global credentials belong to and stays silent.

`settings.locale` on the brand is used when `settings.mail.locale` is absent.

### Upgrading

`SingleSend` and `CampaignSender` each take one new constructor argument
(`BrandMailer`). Both are resolved from the container everywhere in this
package; only a host that builds them with `new` has to add the argument.
`SendMessageJob::handle()` and `SubscriptionService` are unchanged in shape —
they resolve it from the container so that existing callers keep working.

## 2.0.1 — 2026-08-09

### Fixed — the sibling constraint excluded the new majors

`goldnead/statamic-leadhub` was pinned to `^1.4` to the 1.x line. LeadHub 2.0.0 and Marketing 2.0.0 carry no code change over 1.12.2
and 1.13.0 — that major is the licence switch alone. A site running both this package and an
updated sibling could not resolve its dependencies at all. The constraints now accept both
lines.

## 2.0.0 — 2026-08-09

### Changed — the licence is now proprietary

This is a paid Marketplace addon. `composer.json` declares `proprietary` and the
licence file carries the commercial addon licence instead of MIT. Entitlement is
enforced by the Statamic Marketplace, not by code in this package.

Tags up to and including `v1.13.0` remain MIT. The change takes effect with the next
release.

## 1.13.0 — 2026-08-05

### Added — the person is also addressable as `subscriber.*`

Which merge variables a template could use depended on **which node sent it**.
An automation resolves its own node config against the run, where the person
lives under `subscriber.*`. A `marketing.send_email` body is parsed against the
flat array from `CampaignRenderer::variables()`, which had no `subscriber` key.

Antlers resolves an unknown variable to the empty string, so a template written
for one context rendered its greeting empty in the other — with no error, no
log line and no failed send. `Hallo {{ subscriber.first_name }},` became
`Hallo ,` and the mail went out that way. That is what made it expensive to
find on adriangoldner.com, and it would have hit every future template written
for the marketing node.

`variables()` now offers `email`, `first_name`, `last_name`, `name` and
`unsubscribe_url` a second time under `subscriber.*`. `subscriber` is
marketing's own domain word, not an application placeholder.

The two spellings cannot drift: the alias is derived from the flat array rather
than rebuilt beside it, and applied last in both `variables()` and
`archiveVariables()` — the latter overrides the person keys after the fact, so
re-deriving is what keeps a recipient's name off the public archive page.

## 1.12.0 — 2026-08-04

### Added — `marketing.send_email` sends a template, not only a campaign

The node demanded a campaign handle. It was built for sequences in which every
mail is a campaign, and where a site writes its mails that way it was right.

`adriangoldner.com` does not. Its marketing mails are managed email templates
(`et_templates`), and its automations configure them the way the domain-neutral
`send_email` node in `automations` takes them:

```php
'to'       => '{{ subscriber.email }}'
'subject'  => '{{ subscriber.first_name }}, schön, dass du dabei bist'
'template' => 'welcome-sequenz-1-willkommen'
```

Recipient plus template, not campaign. So the site's seven marketing mails could
not use this node at all and went out through the neutral one instead — which
asks nobody whether the recipient wants marketing mail, because it is also how a
site sends a password reset. Seven live marketing mails with no consent check,
no suppression check, no opt-out check and no frequency cap. The node was
correct and unusable, and that is the defect this release fixes.

**Template mode.** `template` + `to` + `subject` + `list`, alongside the
existing `campaign` + optional `list`. Exactly one of `campaign` and `template`:
both is two different answers to "what is this mail", neither is no answer at
all, and both are reported as configuration errors — before the test-mode
branch, so pressing **Test** finds a broken node rather than the first person to
reach that step three days later.

**The gates are unchanged, in both modes.** Consent (list subscription) →
suppression (fail-closed) → LeadHub `do_not_contact` (fail-closed) → frequency
cap. `SingleSend::sendTemplate()` is `send()` with the campaign replaced by the
three things a template send actually has; everything between the gates and the
delivery is shared code, so the two modes cannot drift apart.

**`list` is required in template mode**, where it was optional in campaign mode.
A campaign carries its own list; a template carries none. Without one there is
nothing to prove the recipient ever agreed to be mailed, and the node refuses
rather than sending unchecked — this is the one place the new mode is stricter
than the old one, deliberately.

**A `mail_class` field**, defaulting to `marketing`. Campaign mode still takes
`Campaign::mailClass()` and ignores this field. Template mode has no campaign to
ask, so the node states it, and the cap exceptions (`transactional`, `digest`,
`reminder`) work exactly as they do on the broadcast path. Anything unrecognised
reads as `marketing`: forgetting to classify a mail costs a delay, never an
exemption nobody asked for.

**A template that resolves to nothing fails.** The campaign path falls back to
the built-in layout for an unknown template handle, which is right there — the
content is the mail and the layout is the frame. Here the template *is* the mail,
and the same fallback would deliver an empty one under a subject the reader
recognises. `statamic-email-templates` stays optional: without it, template mode
resolves against marketing's own template repository, and a slug that answers to
neither fails with a message naming the missing package instead of a fatal error
on its facade.

### Changed — a `marketing_messages` row may belong to no campaign

`campaign_handle` becomes nullable and `template_handle` is added beside it.
Exactly one of the two is set on every row.

A template send has no campaign — not a draft one, not a hidden one, not a
synthetic handle that resolves to nothing — and `NULL` says that literally.
It is also the useful encoding: `Message::forCampaign()` and every campaign
report are a `where campaign_handle = ?`, which never matches `NULL` on any
engine, so a template mail stays out of numbers it was never part of without a
single one of those queries being touched. A placeholder handle would have been
counted by all of them as a campaign that does not exist.

`template_handle` keeps the row self-describing. "Which mail was this" is the
first question a bounce, a complaint or a support request asks, and it has to be
answerable from the row alone.

The migration is additive and carries existing rows and indexes through SQLite's
table rebuild; `tests/Migrations/CampaignlessMessagesTest.php` runs a populated
1.6.3 install forward and checks both.

### Note

`campaign` is no longer marked `required` in the node's schema. That is not a
loosening — a form that demands both fields cannot express a node that takes
exactly one of them, so the rule moved into `execute()`, where it can say which
of the two mistakes was made. Existing campaign-mode nodes are unaffected in
every respect: same config, same gates, same classification, same message row.

## 1.11.2 — 2026-08-04

### Fixed — the archive took `/newsletter` from the host application

The newsletter archive shipped **on** by default and registered its routes
unconditionally. Both were wrong, and together they took a public URL from the
site that installed this package.

`adriangoldner.com` has its own `/newsletter` page. Upgrading this addon there
stopped it rendering: two of the site's Inertia smoke tests began reporting
"Not a valid Inertia response" for that exact path. The addon's archive index had
won the route, during a `composer update`, without anyone being asked.

Two changes:

- **`marketing.archive.enabled` now defaults to `false`.** Set
  `MARKETING_ARCHIVE=true` to switch it on. A package may not claim a readable
  public path on installation.
- **The routes are registered only when it is on.** Checking the flag inside the
  controller was not enough — the route still existed and still matched first, so
  a host page on that path was unreachable even with the archive switched off.

Three tests pin it: no `marketing.archive.*` route exists while off, the
configured prefix is left unclaimed, and a host route on `/newsletter` still
answers.

**A correction to the 1.10.0 entry.** It said both features "ship inert" and that
a `composer update` "changes neither what is sent nor what is public". The first
half was true of the frequency cap. The second was not true of the archive, and
this release is what makes the sentence honest.

Nothing else changed. Sites that want the archive set one environment variable.

## 1.11.1 — 2026-08-04

### Fixed — the addon could not be installed on a current Statamic 6 site

`symfony/yaml` was constrained to `^6.0|^7.0`, and so was `goldnead/statamic-leadhub`,
which this package requires. Statamic 6.26 on Laravel 13 ships `symfony/yaml` v8, so
`composer require goldnead/statamic-marketing` on a site created today failed to resolve
with "the package is fixed to v8.1.2 by a partial update".

Widened to `^6.0|^7.0|^8.0`, and the leadhub requirement now resolves to v1.12.1, which
carries the same widening. The addon uses exactly `Yaml::parse`, `Yaml::dump` and one
`DUMP_*` constant, all unchanged across Symfony 6, 7 and 8. The suite runs green against
v8.1.2: 311 passed, 2128 assertions, PHPStan and Pint clean.

**How this was missed.** Installing the package into an empty directory succeeded, because
Composer was free to pick `symfony/yaml` v7 there. A real Statamic site already has v8, and
nothing can move it. An empty-directory install proves a package has *some* resolvable set,
not that it fits the environment it is built for.

## 1.11.0 — 2026-08-04

<!--
    Additive. Nothing existing sends differently: the new node is a node
    somebody has to place, and the one-recipient send path is new code that no
    existing caller reaches.
-->

### Added — `marketing.send_email`, the send node a sequence is built out of

`goldnead/statamic-automations` can already do the timing a sequence needs —
delays, wait-until windows, branches, brands. What it could not do was send a
*marketing* mail, because everything that makes one different from an ordinary
mail is this addon's domain: which list carries the consent, whether the
address is suppressed, whether the person has opted out, and whether they have
already had their three mails this week.

So the node lives here and is contributed to the builder, rather than
`automations` learning what a newsletter is. It sends one campaign to the
contact the run is about, through `Sending\SingleSend`, which asks the four
questions in the order the send path has always asked them:

1. **Consent** — a subscribed subscription on the configured list, or nothing
   is sent. Not even to an address the flow otherwise knows perfectly well.
2. **Suppression** — the hard no, and the only gate that fails *closed*: a
   check that cannot be answered blocks the send.
3. **Opt-out** — LeadHub's `do_not_contact`, which is what the preference
   centre and an editor's manual opt-out both write. Also fail-closed.
4. **Frequency cap** — last, because it is the only one that says "later"
   rather than "no", and there is no point deferring a mail to an address that
   may never receive it at all.

**This is not `ThrottleNode`.** That node throttles one flow. The cap counts a
*person's* marketing mail across every flow, every campaign and every broadcast
in the same brand — two sequences that each throttle themselves correctly still
add up to six mails a week for somebody who is in both. Only a node on the
marketing send path can see that.

**And not `automations`' own `send_email`**, which stays domain-neutral: an
address, a subject, a body, and no opinion about consent, because it is also
how a site sends a password reset.

What a gate answers turns into what the run does:

- *Blocked* ends the run. Not "skip this mail and carry on to the next one":
  every later step of a marketing sequence is more marketing mail.
- *Capped* pauses the run and asks again later — the same deferral budget the
  campaign path spends, so a reader is held back for the same length of time
  whether the mail came from a broadcast or from a sequence.
- *Out of deferrals* sends nothing, lets the flow continue, and writes a
  warning naming the recipient and the campaign, so somebody asking in three
  months why the third mail never arrived can be answered.

The mail is an ordinary campaign — authored in the campaign editor, left in
draft — and the send writes a real `marketing_messages` row, so opens, clicks,
bounces, the unsubscribe link and the ESP feedback loop all work exactly as
they do for a broadcast. The campaign is never marked sent, because it is the
content of a step rather than a broadcast that happened.

### Added — `Sending\SingleSend`

The marketing send path for exactly one recipient: `StartCampaignJob` +
`SendMessageJob` with the fan-out removed and all four gates kept. Usable on
its own, and the reason the node above is thin enough to read.

### Changed

- `Integrations\Automations\AutomationsBridge` registers the node as
  **built-in** and contributes the `marketing.campaigns` / `marketing.lists`
  option sources. Built-in because the node is this addon's own surface in the
  builder; gating it behind the orchestrator's Pro licence would make a
  marketing feature depend on an automations edition.
- `Models\Subscription` carries `@property` annotations for `email`,
  `list_handle` and `contact_uuid`.
- `.phpstan/automations-stubs.php` keeps the new node inside level-5 analysis
  even though the optional sibling is absent, exactly as the webhook-manager
  stubs next door do. The live check that the class still satisfies the real
  interface is `tests/Integration/AutomationsIntegrationTest.php`, run by
  `scripts/test-siblings.sh`.

## 1.10.0 — 2026-08-03

<!--
    Both features are additive and both ship inert: the frequency cap is off,
    and no campaign is in the archive until somebody puts it there. A
    `composer update` therefore changes neither what is sent nor what is public.
-->

### Added — the newsletter web archive

A campaign existed only as an e-mail. Anyone who wanted to read it in a browser,
link it, or find it later could not, and every "can you send me the last issue"
was answered by hand.

Each campaign can now be released to a public web version on a readable,
guessable URL — `/newsletter/{handle}`, a slug and not a token, because the
token link is the personalised one and this is deliberately the other thing.
With it come a chronological index per brand, an RSS feed, and the head tags a
search engine and a share preview need: title, description, canonical, Open
Graph.

**Off by default, per campaign.** Applying the migration publishes nothing, and
the flag is not on the edit form — it is on the report page, because `update()`
refuses a campaign that has been sent and "should this be public" is a question
that gets asked afterwards. A campaign can carry a price, a segment's context or
an individual address; putting a year of that on the open web because a package
moved is not a decision an addon may take.

**Not released answers 404, not 403.** 403 is the accurate status and the wrong
one to send: it confirms that a campaign with this handle exists, which turns a
guessable URL into a way to enumerate unpublished issues by name. The archive
says nothing about what it is not showing — a draft, another brand's campaign
and a handle nobody ever used are the same answer.

**Nothing on the page counts.** The web version goes through the existing
`CampaignRenderer`, not a second implementation, and it goes through it with no
message — which is what removes the open pixel and the click rewriting. That is
a correctness property rather than a preference: an open in the archive is not
an open of the e-mail, and a click counted with no recipient behind it would be
added to the campaign's rate as if somebody who received the mail had clicked.
Both numbers would go up and mean less.

**Personalisation resolves neutrally.** `{{ first_name }}` and `{{ name }}` come
out as a configurable word (`archive.neutral_name`, translated by default)
rather than as raw braces — the embarrassing failure — or as an empty string,
which turns `Hallo {{ first_name }},` into `Hallo ,` on a page search engines
index. `{{ email }}` stays empty: there is no address this copy went to, and a
made-up one in "this mail was sent to …" is worse than a gap.

The page is served with `default-src 'none'` and no script source, so a
`<script>` that reaches a template cannot run against the site's origin. It is
deliberately *not* the CP preview's `sandbox`: an opaque origin is not something
a page meant to be read and shared can be.

### Added — frequency caps, and the classification they rest on

An upper bound on how much marketing mail one contact receives in a rolling
window — three in seven days, by default, once switched on.

**The exceptions are the rule, so they are a contract.**
`Goldnead\Marketing\Contracts\MailClass` names four kinds of outgoing mail —
`marketing`, `transactional`, `digest`, `reminder` — and the cap acts on
`marketing` alone. A community digest is the rhythm somebody subscribed to, not
the extra mail the cap exists to limit, so counting it would mean the digest ate
the budget and silenced everything else. A password reset is somebody waiting on
a screen. An event reminder that arrives late is a missed event, not a quieter
inbox. None of that can be decided by whichever addon happens to be sending, so
the class travels with the mail and any package in the family can name one
through `Goldnead\Marketing\Contracts\FrequencyCap`.

Unknown or absent reads as `marketing`. Forgetting to classify costs a delay;
it never buys an exemption nobody asked for.

**The decision is taken at the send, not at the enqueue.** A campaign snapshots
its audience and hands the queue one job per recipient, and those jobs sit
behind a throttle, a retry or a stopped worker — sometimes for days. Whether
somebody has had their three mails is a fact about the moment the mail leaves.
Both directions are tested: a recipient who was under the limit when the job was
created and over it by the time it ran is held, and one who was over it then and
under it now is sent.

**A capped message is moved, not dropped.** It goes back on the queue and is
tried again; only when its deferral budget runs out is it discarded — with
`status = capped` on the row and a warning in the log naming the campaign, the
recipient and the limit. Silent discarding is the version where somebody asks in
three months why they never got the March issue and nobody can answer. `capped`
is a different word from `skipped` on purpose: skipped means the address may not
be mailed, capped means it may and was not.

While a message is deferred it stays `pending`, which is load-bearing: a
campaign is marked sent once nothing is pending, and a deferred message under
any other status would let it report itself finished while people were still
waiting.

**On the `sync` connection there is no later.** A dispatch runs inline and a
delay is ignored, so pushing a message back would re-enter the same code
immediately and spend a three-day deferral budget inside one request, ending in
a discard that reads as if three attempts had been made. There, the message is
discarded once and the log says exactly why.

Counting is keyed on the normalized address rather than the subscription:
somebody on four lists is one person with one inbox, and per-subscription
counting would have handed them four times the cap while the config still said
three. The window is measured on one clock end to end — `now()` writes the log
row and `now()->subHours()` reads it back — because Laravel's `datetime` cast
serialises a zoned Carbon without converting it, and a window built on a value
that crossed a timezone is wrong at both edges by that offset. There is a test
that runs the whole flow in Europe/Berlin.

The cap falls **open**: a check that cannot be answered lets the mail through
and says so in the log. That is the deliberate opposite of the suppression gate,
which falls closed and aborts the campaign. Suppression is the only thing
between a send and an address that said no; the cap is between a send and
somebody who has been hearing from us a lot, and refusing to send because a
count failed would trade a real delivery failure for a hypothetical annoyance.

**Visible at the contact.** Where a cap is configured, each subscriber row shows
how many marketing mails they have had inside the window against the limit, and
how many campaigns have actually been held back from them. Without it, "capped"
on a campaign report names a message that nobody can trace back to a person.

### Changed

- `SendMessageJob::handle()` takes a fifth argument, the `FrequencyCap`. The
  gate order in the send path is now suppression → what the reader has said they
  want → the cap, which is the order in which "never", "no" and "not yet" have
  to be asked.
- The archive route uses `{marketingCampaign}` rather than `{campaign}`. Route
  parameter names are application-wide, and `campaign` is a word half this
  family could reach for; a sibling binding it would resolve our handle against
  its own repository and 404 every archive page. The name never appears in a
  URL, so the prefix costs nothing.

### Fixed — every tracked link in a campaign sent through Brevo was a 403

Brevo rewrites every `href` in the HTML part of a message onto its own click counter, and when that
counter forwards the reader it appends `_se`, the recipient address in base64, in front of the rest of
the query. Laravel signs the whole query string. One appended parameter is therefore not the URL that
was signed, and `ValidateSignature` answers 403 before `TrackingController` runs.

Measured at the QA hub against a real `marketing_messages` row, not reasoned about: without a signature
403 — with a valid signature no longer 403 — with a valid signature **plus `_se`** a 403 again. The
appended parameter destroys exactly the signature check.

**What that cost.** On a campaign sent through Brevo it hit *every* tracked link, which is every
absolute `http(s)` link in the message. Twice over: the reader never reached the destination, and the
click was never counted either, because the middleware aborts ahead of `recordClick()`. Confirmation
and unsubscribe links came through unharmed — their token is in the path and nothing about them is
signed — which is why the failure looked partial rather than total. Preference-centre links did not:
they were missing from the renderer's exception list, so they were rewritten like any other link and
inherited the same 403, leaving people unable to change what they receive.

**The fix, and the line it does not cross.** `delivery.ignored_query_parameters` names the parameters a
sending platform may append without invalidating the signature — eleven of them, each one a name a real
provider adds, each one commented with which. Everything else is still refused.

The boundary matters more here than in the same fix in `statamic-preference-center`, where a magic
link's payload sits in the path. This route carries its destination **in the query**, as
`?url=https://…`. A `url` on that list would not be a weaker signature, it would be an open redirect on
the sender's own domain with the sender's own reputation behind it. So `Support\TrackingParameters`
refuses to ignore `url`, `expires` or `signature` — in any casing, and through any comma-separated
smuggling — however the config is edited. The tests prove the refusal at the endpoint, with `url` on
the live ignore list: an edited destination is still a 403 and still counts no click.

The list is read per request rather than baked into the route, because this addon merges its config
after Statamic has loaded the route files, and because `route:cache` would otherwise freeze whatever
was on the list the day the cache was built.

### Added — `delivery.mail_headers`

The other half of the answer: the per-message header that asks the provider not to rewrite the links at
all, added verbatim to campaigns and double-opt-in mail. Mailgun, Postmark, Mailjet, SparkPost,
SendGrid, Mandrill and Elastic Email each have one, verified against their own documentation and
tabulated in `config/marketing.php`. Brevo has none, and none is coming — there the ignore list above is
not defence in depth, it is the only thing that works. Empty by default: an addon that guessed your
provider and changed how it behaves would be worse than one that asks.

### Fixed — preference links are no longer rewritten

Unsubscribe and confirm were already out of the click redirect: their token is in the path, and they
are the routes a reader has to be able to reach when everything else has failed. The preference page
belongs in that group and was not in it, so it went through the signed redirect and took the 403 above
with it — the one reader who acted on the footer got an error page instead of their settings.

It is not fixed by adding a path. Since 1.9.0 marketing serves no preference page: it belongs to
`goldnead/statamic-preference-center`, and where its route lives is that addon's business, not
something this renderer may spell out. The renderer asks `Support\PreferenceLink` — the one resolver
that already decides where a subscriber's links point — for this reader's own self-service URLs, and
keeps what comes back out of the redirect. Install the preference centre and its links are exempt;
install nothing and marketing's unsubscribe page is. Neither case needs a path written down twice.

The token is cut off the end of each answer, so the exemption covers the page rather than the one URL:
a footer that appends `?utm_source=` to `{{ unsubscribe_url }}` survives too. Ordinary links are still
tracked with the centre installed, which is its own test — an exemption that widened to the whole host
would stop counting every click in silence.

### Fixed — CI

Nothing in this section reaches an installed site: it touches `.github/workflows/`,
`scripts/test-siblings.sh` and `composer.json`'s repository metadata, and no runtime file.
`resources/views/`, `lang/` and `resources/dist/` are byte-for-byte 1.9.0. (`src/`, `config/` and
`routes/` are not — the click-tracking fix above changes them.)

- **The cross-addon integration job ran no tests at all.** `scripts/test-siblings.sh` staged its
  throwaway copy with `git archive HEAD`, and `git archive` applies `.gitattributes` `export-ignore`
  — which since the packaging sweep earlier today holds `/tests`, `/phpunit.xml` and `/scripts`. The
  staged copy therefore had no test suite and no PHPUnit config, and Pest aborted with `The test
  directory [%s] does not exist.` Staging now goes through `git read-tree` into a scratch index plus
  `git checkout-index`, which is the same HEAD content without the export filter. The
  `export-ignore` list is correct for what a site downloads and is unchanged.
- **A skipped integration run no longer passes for green.** All seven tests in `tests/Integration`
  call `markTestSkipped()` when their sibling class is missing, so a run where the siblings failed to
  install or their bridges failed to boot exited 0 and read as a pass — the state these tests were in
  for their entire existence. The script now asserts against the JUnit report that tests ran and none
  skipped. (`--fail-on-skipped` is not enough: Pest 3 accepts the flag and exits 0 anyway.)
- **The optional siblings come from Packagist.** `goldnead/statamic-automations` and
  `goldnead/statamic-webhook-manager` were published today, so the script requires the newest stable
  release of each instead of writing VCS repository entries and pinning `*@dev` — which tested
  unreleased sibling branches against a released addon. Only their `src/`, `routes/`, `config/` and
  `database/migrations/` are needed, none of which is export-ignored, so a dist install is correct
  and `--prefer-source` is not. Local checkouts via `AUTOMATIONS_PATH`/`WEBHOOK_MANAGER_PATH`/
  `LEADHUB_PATH` still work, and are now resolved to absolute paths before the script changes
  directory — the documented relative form pointed at nothing.
- **`Show what actually resolved` failed on every matrix cell.** `composer show` takes one package,
  and it was handed four: `Too many arguments to "show" command`. It is `composer show --direct` now,
  and the `--prefer-lowest` job prints the same table.
- **`composer validate` is strict.** `--no-check-publish` existed only to hide "this package is not
  publishable" while the siblings were private. They are public, so the flag is gone and `--strict`
  replaces it.

## 1.9.0 — 2026-08-01
### Security — the campaign preview ran in the Control Panel's own origin

`GET marketing/campaigns/{handle}/preview` returns HTML a Control Panel user wrote: the campaign body
and the e-mail template wrapped around it. It was served from a Control Panel route into a
same-origin `<iframe>` with no `sandbox` attribute and no Content-Security-Policy. So a holder of
`manage marketing templates` could put a `<script>` in a template and have it execute with the
session of whichever super user previewed a campaign using it. Not cross-site — the script was
already inside the site, one permission tier below the account it reached.

The barrier is two-sided, because either side alone is a single point of failure on a
privilege-escalation path. The response now carries `Content-Security-Policy: sandbox; default-src
'none'`, which puts the document in a unique opaque origin with scripts off and holds even when the
HTML is opened straight into a tab — which the "open in new tab" link invites. Images and inline
styles are handed back explicitly, because an e-mail preview without them is not a preview; scripts
never are. The iframe carries `sandbox` with neither `allow-scripts` nor `allow-same-origin`, which
holds when the header does not reach the parser. `tests/Feature/CampaignPreviewIsolationTest.php` and
`tests/js/preview-sandbox.test.js`.

### Changed — the preference page belongs to the preference centre now

**Breaking for anyone linking to `/!/marketing/preferences/{token}` by hand.**

`goldnead/statamic-preference-center` serves one page over marketing's lists, notification types and
the suppression state. Marketing shipped its own copy of that page — the same `data-*` contract, the
same error split, the same class names — and kept linking to it, so installing the preference centre
changed nothing a reader could see: the footer link still landed on the single-list page.

- `resources/views/partials/preferences.blade.php`, `resources/views/preferences.blade.php`,
  `PreferencesController` and the `marketing.preferences` routes are removed.
- Marketing keeps exactly one unsubscribe path — the tokenized landing page and the RFC 8058
  one-click endpoint — and it works with no optional package installed. Stopping mail is a legal
  obligation and may not depend on someone having chosen to install something.
- `src/Support/PreferenceLink.php` is the single place that decides where a link goes: the preference
  centre where it is installed, marketing's own unsubscribe otherwise. Detection is `class_exists()`
  plus the route registry — the centre registers its token route conditionally, so class-present and
  route-absent is a real state. Never `method_exists()` on a facade class; that is `__callStatic`
  and it is false for every proxied method, which is how automations 1.0.3 disabled every LeadHub
  action node on real installs.
- The `List-Unsubscribe` header stays on marketing unconditionally. A provider POSTs it expecting an
  unsubscribe, not a form.
- `MarketingSubscribed` / `MarketingUnsubscribed` keep their payload contract: `unsubscribe_url` still
  means marketing's own endpoint. `preferences_url` is added beside it.

`SubscriptionPreferences` is untouched — it is the consent logic, and the preference centre reads it
rather than reimplementing it. Its two test files now drive it at the service layer instead of
through the removed page, with the same assertions.

### Fixed — a German Control Panel showed an English addon

The Vue layer calls `__()` with the English sentence as the key, which resolves through the JSON
loader rather than the `marketing::` namespace the PHP lang files serve. There was no JSON file and
no registered JSON path, so nav and flash messages came out German from the PHP files and the entire
screen behind them stayed English. `resources/lang/de.json` covers all 102 strings; `en.json` is the
identity map so the set is diffable. `tests/Feature/CpTranslationCoverageTest.php` reads the sources
rather than a list, so a new `__('…')` fails on the day it is written.

Also: `CampaignController::preview()`'s 422 message was a hardcoded English string on an error path
while every other message in the file went through `__()`.

### Fixed — CI was checking one of three siblings and one axis of two

- `composer.json` declared `laravel/framework: ^11.0|^12.0|^13.0`. Every 11.x release is withdrawn
  behind security advisories, so that line was not untested but uninstallable. Narrowed to
  `^12.0|^13.0`, with `orchestra/testbench` and `pestphp/pest` widened to match — Laravel 13 does not
  resolve otherwise.
- The test matrix now varies PHP **and** Laravel, adds a `prefer-lowest` run, a MySQL run against the
  `phpunit.mysql.xml` that had been in the repo unused since the InnoDB key-length incident, and a
  run of `scripts/test-siblings.sh`, which had also never run in CI — so the seven cross-addon
  Integration tests had only ever been skipped, which reads as passing in a run summary. Every cell
  was resolved with `composer update --dry-run` first; PHP 8.2 with Laravel 13 is excluded because it
  cannot resolve.
- The workflows checked out one of three required siblings, described it as a path repo (it has been
  a VCS repo for several releases) and gave Composer no credentials of its own — `actions/checkout`
  scopes its token to its own checkout. Replaced with `COMPOSER_AUTH`.
- `scripts/test-siblings.sh` rewrote a path repository that no longer exists, and could abort on the
  `cd` in front of it under `set -e`.

### Changed — Control Panel polish and release hygiene

- The dashboard hand-built two tables and two empty states; both are native components now.
- `text-gray-700`, `bg-white` and `max-w-5xl` do not follow the CP theme or the width toggle.
- `icon="email"` and `icon="template"` are not filenames in the Statamic icon set.
- Primary actions on the dashboard are in the command palette.
- Pint, Larastan (level 5 with a baseline), `.gitattributes`, and `extra.statamic` gaining `slug`,
  `url`, `developer` and `developer-url` — without them the manifest carried four nulls and the CP
  addon card had no developer link.
- The README install command could not work for anyone and omitted two of three hard dependencies.

## 1.8.1 — 2026-07-30

### Fixed — the one page that could hand back what the gate had just taken away

1.8.0 put `goldnead/statamic-suppression` in front of every path that puts a mail on the wire. The
preference page is not one of those paths, which is why it was not in the list, and the reasoning was
sound as far as it went. It is also the only surface in this addon that **writes consent back** — and
it was still asking the older, narrower question: `do_not_contact` on the LeadHub contact, and the
subscription's own `bounced`/`complained` status. Nothing asked the table the gate reads.

**What was possible while that was true.** Take an address that hard-bounces or files a spam complaint
after 1.8.0. The provider event is recorded in `suppressions` and nowhere else: it does not set
`do_not_contact`, and it does not rewrite this addon's subscription row unless the addon's own ESP
ingress happened to see the same event. The unsubscribe token in every mail that address was ever sent
still resolved. Opening it produced a page with every row switchable, ticking them all was accepted,
and the addon wrote fresh consent records — `reason: preference_center`,
`consent_proof: unsubscribe_token`, into the LeadHub timeline — for an address that was blocked at the
time it did so. A subscription that had been ended came back as `subscribed`; a list the person had
never been on could be created outright.

Measured on the QA hub against v1.8.0 before this release was written, not reasoned about: an address
carrying one active `complaint` row in `suppressions` (brand-scoped, `do_not_contact = false`, both
subscription rows still `subscribed`) opened its preference page and got **13 lists, none of them
disabled**. Removing nothing and simply ticking every box returned **13 subscriptions where there had
been 2** — eleven of them to lists the address had never been on — with no refusal and not one error
message on the page.

No mail went out. The gate held at all four send paths, so the block did its job at the door. What was
damaged is the record and what happens after it: a complainant carries a consent trail dated *after*
their complaint, and the day somebody legitimately releases a suppression — a mailbox restored, a
bounce that turned out to be an outage — that address is subscribed to lists it never asked for and
starts receiving them. And the token is not a private thing. It is repeated in every mail this brand
sends and has passed through mail clients, forwarding rules, scanners and link checkers. "Only the
person could have done it" was never the claim.

The rule this violated is the one 1.7.0 wrote down as the difference between a feature and a hole:
**the token may end consent, and may restore consent the person themselves ended, but may never lift a
block.** For one release that sentence was untrue whenever the block lived only in the suppression
table — which, since 1.8.0, is where provider events go.

### Changed — the page asks what the send paths ask, per row and in one brand

`SubscriptionPreferences` now reads **both** signals and treats either one as a block: `do_not_contact`
on the contact, and `Goldnead\Suppression\Contracts\Gate`. Neither replaces the other. An editor's
opt-out in the CRM still lands only on the contact; a provider bounce lands only in the table.

Two details that are not incidental:

**One question per row, not one for the page.** The rows of a preference centre do not all carry the
same mailbox. A person who holds a second list under a second address is found through the same
`contact_uuid`, and that row would be mailed at *its* address — so a single question asked for the
token's address would answer for the wrong mailbox on every other row. It is still one query;
`suppressedAmong()` takes the batch.

**One brand, and it is the page's own.** No brand is passed, so the gate resolves the current one,
which `SetBrandFromRouteValue` derived from this very token — the same brand whose lists are on
screen. That is what makes decision D1 land per row rather than as a blanket: a hard bounce is stored
globally and blocks here, because the mailbox is gone for everyone; a complaint stays in the brand
that received it and must not shut a page belonging to a brand the person never objected to. Asking
"blocked anywhere" would leak one brand's relationship into another; asking only this addon's own
state is what shipped in 1.8.0.

**A gate that cannot answer blocks everything.** "The query failed" and "nobody is suppressed" are not
the same statement. Catching `SuppressionCheckFailed` here is not carrying on — it *is* the closed
answer, drawn as a page whose rows are all un-switchable. It costs an unsubscribe during the outage,
which is the cheap side of the trade: every send path fails closed on the same fault, so there is
nothing going out to unsubscribe from.

The refusal stays in the service and not in the template, for the reason it always was: a disabled
checkbox is a suggestion, and a crafted POST is not. The test that removes `disabled` in the browser
and submits now runs against a block that exists **only** in the suppression table.

### Fixed — a test whose premise leadhub 1.11.0 retired

`PreferenceCenterBrandTest > it shares one contact across the brands` was red on both drivers when
1.8.0 was tagged, and it was not the gate's doing. It asserted that one address in two brands is one
LeadHub contact, so that the identity reached across brands on its own and the brand scope was the
only thing holding it. `statamic-leadhub` v1.11.0 made the flat contact store brand-isolated; it is
now two contacts. The premise is gone, and its going is an improvement.

Rewritten to the case that still proves something. The subscriptions have not changed: both brands
hold a row carrying the same address, and `subscriptionsOfThePerson()` matches on `email_normalized`
as well as on the contact, so `marketing_subscriptions` remains a second route to the person that does
not pass through LeadHub at all. What stops it surfacing is that the person's rows are keyed by list
handle, and **a list handle has exactly one owner across the whole install** — the flat store refuses
a handle another brand holds, and `2026_07_28_000001_restore_global_unique_on_list_handles` enforces
the same thing in the schema. Brand B's membership has no row of brand A's to land on, whatever the
identity match returns. The test now pins that, so the day handles become unique per brand instead, it
fails here and names this page as the consequence to re-check.

### Notes

- Suite: **202 passed, 7 skipped (756 assertions)** on the flat driver, **201 passed, 8 skipped (754)**
  on eloquent, plus **24** Vitest. Green on both drivers, and 1.8.0's known red is gone: +3 new cases
  and +1 that used to fail. The skips are the two sibling-integration files (those addons are not
  installed in this bed) and one flat-only repository case; they are unchanged from 1.8.0.
- Nothing under `resources/views/` changed, so the committed CP bundle is untouched. `npm run build`
  and `npm run build:check` were run anyway and report `FRESH` — the 1.7.0 lesson was that a Blade
  edit is enough to move it, not that a PHP edit is safe to assume about.
- `SubscriptionPreferences::__construct()` takes one more argument. It is container-resolved in every
  code path; only a test building it by hand needs updating.

## 1.8.0 — 2026-07-30

### Added — every send path asks one question, and it is not this addon's question any more

This addon could put a mail on the wire from four places. One of them checked whether the address was
allowed to receive it, in its own way; the other three did not check at all.

- `StartCampaignJob` asked LeadHub's `do_not_contact`, and failed closed when it could not resolve a
  contact — good, and the only one.
- `SendMessageJob` checked `isSubscribed()` and nothing else, so an address blocked *during* a long
  campaign was mailed by a queue that had stopped listening.
- `SubscriptionService::sendConfirmationMail()` sent a double opt-in mail to whatever a public form
  had been given. A blocked address that typed itself back in got mail from us.
- `CampaignSender::sendTest()` sent to any address an editor typed.

All four now go through `goldnead/statamic-suppression`, a new dependency at `^1.0`.

### Changed — the suppression list is a package, not a folder here

**1.7.0's changelog said, in bold, that the preference page reads the state this addon already keeps
"and not a suppression list of its own … there is no second list to drift out of step with the
first."** That sentence was right about the danger and this release does not walk it back — but it is
worth saying plainly what changed, because the shape does now include a list.

What made a second list the wrong answer *inside this addon* is what makes it the right answer
underneath it. A hard bounce is a property of the **mailbox**. It bounces identically whoever sends,
and it damages a sending reputation shared by everything in the application. If the list lived here,
`statamic-notifications` would still write to that mailbox with its immediate mail and its weekly
digest — same application, same reputation, same dead address — and the block would depend on which
addon happened to be sending. That is not one list drifting from another; it is one addon knowing
something and the rest of the install not being told.

So the layer sits underneath, beside `statamic-brand-context` and `statamic-identity-contracts`, and
this addon is a consumer of it rather than its owner. `do_not_contact` stays exactly where it was and
is still read: the gate is an additional signal, not a replacement, and nothing about LeadHub's
opt-out changed.

What did *not* move: the ESP ingress and the Control Panel surface. Those have one feeder and no
second consumer, so relocating them would have bought nothing and cost a dependency.

### Added — fail-closed at the audience, and the reason it is not the segment resolver's rule

`StartCampaignJob` asks once per chunk rather than once per subscriber, and a suppressed address never
becomes a `Message` row at all — a blocked address must not enter a send, not merely fail to leave
one. That also removes the N+1 the old per-subscriber contact lookup carried.

When the gate cannot answer, the campaign is returned to draft and the exception is re-raised. It does
not fall through to "nobody is suppressed".

Twelve lines above it, `resolveSegmentMemberIds()` does the exact opposite: a segment it cannot
resolve is ignored and the campaign goes to the whole list. Both are correct, and the reason is in a
comment beside the catch so the next person to read them does not tidy one into the other. A segment
*narrows* an audience — losing it can only send to more people who already said yes. Suppression is
the only thing standing between the send and an address that said no.

`SendMessageJob` fails a single message rather than the run, because one unreachable read must not
abort a campaign that is already half delivered. `sendTest()` is the one gate that speaks: it throws a
validation error naming the address, because an editor waiting at the screen for a test mail that
silently never arrives learns that the button is broken.

### Added — the backfill, while there is nothing to backfill

`2026_07_31_000001_backfill_suppressions_from_marketing_state` moves what this addon already knew into
the table that can be asked about it: `status = bounced` → `hard_bounce`, global; `status = complained`
→ `complaint`, that row's own brand; `leadhub_contacts.do_not_contact` → `manual`, brand-scoped.

`status = unsubscribed` is **left alone**, and that is the decision in this migration rather than an
omission from it. A per-list unsubscribe is a scoped withdrawal of consent for that list, and
`marketing.unsubscribe.global_opt_out` already defaults to `false` — somebody decided deliberately
that a list unsubscribe is not a global opt-out. Promoting those rows would reverse that decision
inside a migration nobody reads, and destroy legitimate subscriptions on the brand's other lists.

It is idempotent, it never overrules a suppression somebody already released (a released row carries a
name, a date and a stated reason; a backfill does not get to overturn that), and its `down()` removes
only the rows it wrote. It runs today against zero rows, which is the whole argument for writing it
now instead of after a second brand's mail is flowing through the same system.

### Notes

- Suite: **198 passed (733 assertions)** on the flat driver, **197 passed (731)** on eloquent,
  including 11 new gate cases and 5 new migration cases.
- One test fails on both drivers, and it is not this release's:
  `PreferenceCenterBrandTest > it shares one contact across the brands` asserts that one address in
  two brands carries one LeadHub contact. `statamic-leadhub` v1.11.0, released the same day, made the
  flat contact store brand-isolated — so it now carries two. Verified pre-existing by running the
  v1.7.1 tree against this same vendor directory. It belongs to LeadHub's release, not to the gate.
- The new migration is guarded: an install without the suppression tables meets a no-op rather than a
  crash. A migration that dies halfway leaves the addon half-installed, which is worse than a backfill
  that does nothing.
- It is dated `2026_07_31` rather than `2026_07_30` on purpose. Laravel sorts every loaded migration by
  filename across all registered paths, and `2026_07_30_000001_backfill_…` sorts *before*
  `2026_07_30_000001_create_suppressions_table` — "backfill" < "create". The first version of this
  release did exactly that on a real install: the backfill ran first, met its own guard, and did
  nothing, silently. `tests/Migrations/SuppressionBackfillTest.php` now sorts both directories together
  the way the framework does, because the migration bed installs the suppression package separately and
  first, and a bed that agrees with the code is not measuring it.
- `SendMessageJob::handle()` and `StartCampaignJob::handle()` take one more injected argument. Both are
  resolved by the container in every real code path; only a test calling `handle()` by hand needs
  updating.

## 1.7.1 — 2026-07-30

### Fixed — 1.7.0 shipped a control-panel bundle that did not match its source

No behaviour changed and nothing in `src/` was touched. `resources/dist/build` is rebuilt and re-committed, because 1.7.0's copy was already stale on the day it was tagged.

**How a page with no JavaScript on it moved the CP bundle.** `resources/css/cp.css` declares `@source "../views/**/*.blade.php"`, so Tailwind scans every Blade file in the addon for class-name candidates — including the new public preference partial, which has nothing to do with the control panel. That partial contains `<input type="hidden" name="action" …>`, the scanner reads the bare word `hidden` as a candidate, and the compiled stylesheet gains `.hidden{display:none}`. One utility, twenty-one bytes, nothing in the CP uses it.

The size of the change is not the point. **A template edit is enough to change the committed bundle**, and the assumption behind "I did not touch Vue, so I do not need to rebuild" is simply false in this package. `scripts/check-dist-fresh.sh` exists because webhook-manager once shipped a rebuilt source with an un-rebuilt bundle and browsers answered `vue is not defined`; it did its job here and reported `STALE` on a tree that was otherwise fully green across both drivers and Vitest.

Recorded so the next release does not re-learn it: **run `npm run build:check` after any change under `resources/views/`, not only after touching `resources/js/`.**

## 1.7.0 — 2026-07-30

### Added — a preference page, so an unsubscribe link is a choice instead of a door

**What was already right and has not been touched.** The unsubscribe token identifies one *subscription* — one address on one list — so the link has always been per list. Somebody who leaves the newsletter stays on the events. That is the correct model and it is unchanged.

What was missing was everything after it. `unsubscribed.blade.php` was six lines: "you have been removed from X", full stop. It never mentioned that the same brand runs four other lists, and it offered no way to change any of them. On adriangoldner.com, which runs five (`newsletter`, `chorleitung`, `saenger`, `events`, `offers`), a reader who only wanted the events had to wait for four more mails and click four more links to get there. The realistic thing for them to do instead is press the spam button, and that costs the sending domain far more than the four subscriptions were worth.

**The page.** `GET /!/marketing/preferences/{token}` — the same token the unsubscribe link carries, in the same route group, with the same brand derivation 1.5.0 built (`SetBrandFromRouteValue` on `Subscription.token`). It lists every list of that brand with its current state and lets each one be switched on or off. `POST` to the same URL applies a selection or, as a separate and deliberately separated action, ends everything.

**No login, and that is a decision rather than an omission.** Almost no subscriber has an account on the site that mails them, and a registration form standing between a person and their unsubscribe is a dark pattern with a password field on it. The token is the credential. There is also no session to read the brand from — this page is opened by a stranger's browser, exactly like the unsubscribe link, which is why the derivation has to come from the token and not from context.

**The unsubscribe page is now the entry rather than the end.** The unsubscribe still happens on arrival, unchanged; the page then shows what is still running and the controls to change it. That is the one moment the reader is certain to be looking.

**"Unsubscribe from everything" means every list of this brand.** Not the CRM-wide opt-out. Somebody who is done with this brand's mailings has said nothing about another brand's, and nothing at all about transactional mail, which does not rest on consent in the first place. Where an install has switched on `marketing.unsubscribe.global_opt_out`, that setting still applies, through the ordinary unsubscribe path as everywhere else, rather than through a second rule here.

**Switching a list back on does not ask for a second double opt-in.** The token was delivered to the address it belongs to, which is the same proof a confirmation mail collects: send something to the mailbox and see it come back. Asking twice would re-establish a fact the click has already established, and would mean the only way back is to wait for a mail that, by definition, is no longer being sent. The restored consent is written to the LeadHub timeline with `reason: preference_center` and `consent_proof: unsubscribe_token`, so the record says *how* it was given and not merely that it exists. `markSubscribed()` takes that metadata now; called without it, it behaves exactly as before.

### Added — the rule that decides whether this page is a feature or a hole

The token is in **every** mail this brand sends. It has been through mail clients, forwarding rules, corporate scanners and link checkers. So it may end consent, and it may restore consent *the person themselves* ended. It may never lift a **block**.

A hard bounce, a spam complaint, and an opt-out an editor recorded by hand are decisions made *about* an address, not by whoever is holding one mail from it. A click must not undo them. On the page the row still appears and is not switchable, with one sentence that says sending to this address is blocked and nothing more: the reason is known internally and is deliberately not rendered, because the page cannot know who is reading it.

**The check is bound to the state the addon already keeps, not to a suppression list of its own.** `do_not_contact` on the LeadHub contact is what `leadhub.hard_bounce_opt_out` sets, what `leadhub.complaint_opt_out` sets, what `marketing.unsubscribe.global_opt_out` sets, and what the CRM sets by hand. One question covers all four sources, and there is no second list to drift out of step with the first. Row-level blocks — a subscription sitting at `bounced` or `complained` — are read off the row.

Blocked rows are left alone in **both** directions. Saving the form without a blocked row's checkbox does not rewrite it to `unsubscribed`: that status is the reason the sending path stopped, and overwriting it as a side effect of somebody adjusting a different list would lose it.

**The enforcement is in the service, not the template.** A disabled checkbox is a suggestion; a crafted POST is not. `SubscriptionPreferences::apply()` refuses regardless of what arrives, and the test that matters most in this release posts the full list of handles for a blocked contact and requires that nothing is created and nothing is changed.

### Added — what the token discloses, written down on purpose

The page shows the address the token belongs to and which of this brand's lists it is on. That is a deliberate trade, recorded in `PreferenceCenter`'s own docblock rather than left implicit: the token was delivered to that mailbox and is repeated in every mail the brand sends, so whoever holds it can already read the mail those memberships are visible in. It grants nothing that was not already there, and without it the page cannot do its job.

What the token must not do is widen. It never reaches past its own brand, and a handle belonging to another brand is answered exactly as a handle nobody has — telling a stranger which handles exist elsewhere on the install is telling them which brands exist.

### Changed — the public pages can show what the server refused

1.5.3 took "the button did nothing and said nothing" out of the control panel. The same failure out here is worse, because a reader who cannot see why a change was refused does not file a ticket, they report the mail as spam. Errors that belong to a row are rendered under that row; anything else lands in a block above the form. Nothing the server says can fall through the floor.

### Unchanged — the RFC 8058 one-click path

`POST /!/marketing/unsubscribe/{token}` still answers `204` with an empty body and no page, and is still exempted from the forgery check. That endpoint is for Gmail and Outlook, not for people; giving it a body would break deliverability. A test now pins the empty body as well as the status, so the preference work cannot leak into it later.

### Added — twenty checks, and a demonstration of which rule each one holds

`tests/Feature/PreferenceCenterTest.php` (14) covers the page itself; `tests/Feature/PreferenceCenterBrandTest.php` (6) covers it under multi-brand. The suite is 183 on the flat driver and 182 on eloquent, from 163 and 162.

**Demonstrated rather than asserted.** With `src/`, `routes/` and `resources/` stashed and the two test files left in place, 18 of the 20 fail and the 163 that were green before stay green. The two that pass are meant to: one pins that the RFC 8058 endpoint is unchanged, the other pins the premise the multi-brand file rests on.

Two narrower demonstrations name what each group actually holds:

- With the block check neutralised so it always answers "not blocked", exactly two cases fail, and the first thing they report is a *new subscription created for a contact the sending is blocked for*. Nothing else in the file moves.
- With the brand derivation removed from the two new routes, five of the six multi-brand cases fail. The sixth passes, correctly: it asserts that both brands' subscriptions carry the **same** `contact_uuid`, because LeadHub keeps one contact per address. That is the premise — the identity that finds a person's other subscriptions matches across brands on its own, and only the brand scope stops it. It is used as the same address in both brands throughout that file for exactly this reason.

### Added — German and English text for the page

`resources/lang/{de,en}/public.php`. Somebody reading this page came to leave, so the tone is the same plain register the rest of the public pages use: no exclamation marks, no persuasion, no offer to reconsider. The one sentence about blocked rows says that sending is blocked and stops there.

## 1.6.5 — 2026-07-30

### Fixed — the scheduled send was registered twice

`schedule:list` carried `marketing:send-scheduled` twice on every real install. The registration hung off `app->booted()`, and in a Statamic application those callbacks fire twice — something this package already knew, because `registerSiblingBridges()` says so in its own comment and leans on the bridges being idempotent. A schedule registration is not idempotent, and nothing had noticed.

Measured rather than reasoned about: `registerSchedule()` is called once, the booted callback runs twice.

**Nothing broke, and only by accident.** `onOneServer()` with a fixed name means the second copy loses the mutex and is skipped. That is luck, not design — the next command added here without `onOneServer()` would simply run twice. `callAfterResolving(Schedule::class)` binds to the Schedule singleton instead, so the callback runs once no matter how often the application announces that it has booted.

### Added — a check that can actually go red

The first version of the accompanying test passed against the unfixed provider, because Testbench fires the booted callbacks only once and never reproduced the condition. It now replays them, which is what a Statamic application does. That replay is the load-bearing part of the file: a check that cannot fail is not coverage.

It counts whatever is registered rather than asserting against today's list, so a command added later is covered without anyone remembering to come back. It is scoped to this package's own commands — a sibling carrying the same defect is a finding to report there, not a reason to fail here.

## 1.6.4 — 2026-07-28

### Fixed — updating from before 1.3.0 dropped the consent unique and did not replace it

**Affected: installs created under 1.2.1 or earlier that updated to 1.6.1, 1.6.2 or 1.6.3. Nothing else.** An install that had already run `2026_07_24_100001` — anything on 1.3.0 or later — is untouched by this, because a migration that is recorded as run never runs again.

**How to tell whether it happened to you.** Update to 1.6.4 and run:

```
php artisan marketing:consent-integrity
```

It reads the indexes that are on `marketing_subscriptions` right now and the rows that are in it, and says plainly whether one address on one list is still one consent record. It changes nothing.

Three other fingerprints, in case the update is still in front of you rather than behind you:

- `php artisan migrate` stopped with `SQLSTATE[42000] … 1072 Key column 'uniqueness_key' doesn't exist in table` (MySQL) or `SQLSTATE[23000] … UNIQUE constraint failed: index 'ms_brand_list_email_unique'` (SQLite);
- running it a second time stopped with something else entirely — `1060 Duplicate column name 'brand_id'`, or `duplicate column name: brand_id` — which is the interrupted first step complaining, not the actual problem, and is the message most likely to send you looking in the wrong place;
- `select * from migrations where migration like '%add_brand_id_to_marketing%'` returns nothing, while `marketing_subscriptions` already has a `brand_id` column.

**What was wrong.** 1.6.1 added `uniqueness_key` to the create-table migration for `marketing_subscriptions` and, in the same commit, rewrote the already-published `2026_07_24_100001` to build the consent unique over that column. On a fresh install the column is there, because the create-table migration now makes it. On an install created before 1.3.0 the table predates the column, the create-table migration is recorded as run and never runs again, and `2026_07_28_000002` — the migration that adds the column to existing installs — sorts *after* the one that had already started using it.

**What that cost.** Not the abort. The state it left behind. Neither engine rolls DDL back, and the statement that failed came *after* the one that dropped `(list_handle, email_normalized)`. So the update ended with `marketing_subscriptions` carrying no consent unique of any kind, and with the migration not recorded, so nothing in the install knew. The sign-up form kept working; it stopped refusing duplicates. The most expensive promise this addon makes — one address, one list, one consent record — was open, silently, until somebody happened to look.

The two engines got there differently and it is worth writing down. MySQL refuses outright with ERROR 1072. SQLite reads a double-quoted identifier that resolves to no column as a *string literal*, so `create unique index … ("brand_id", "uniqueness_key")` quietly became a unique over `brand_id` and a constant — unique on the brand alone. On an empty table that is accepted and then corrected seconds later by `2026_07_28_000002` in the same `migrate` run, which is exactly why it was never seen here: the development hub and every test install are empty. On a table with rows the second row collides and the statement dies.

**What changed.** `2026_07_24_100001` now decides which consent unique to build from the schema it actually finds. Where `uniqueness_key` exists it builds the hash index as before. Where it does not, it builds the brand-scoped natural tuple `(brand_id, list_handle, email_normalized)` — which is not a new invention but precisely the index 1.3.0 through 1.6.0 shipped, fits InnoDB at 2048 of 3072 bytes, and is converted to the hash form by `2026_07_28_000002` moments later in the same run.

Correcting the order alone would have fixed the next install and left every install that already broke exactly as broken, so the whole migration is now re-runnable: it adds `brand_id` only where it is missing, drops only indexes that are actually present, does nothing at all where the wanted index is already in place, and stops with the offending values named rather than a bare integrity error where the rows cannot carry the index. Re-running it on a half-migrated install finishes the update and puts the consent unique back.

**If duplicates were created in the meantime.** They are real sign-ups that a form accepted while the constraint was missing, so nothing here deletes them. `php artisan migrate` refuses and names the list/address pairs it found; `marketing:consent-integrity` prints every colliding row with its id, status, confirmation date and source. Which of them is *the* consent record — the one whose confirmation timestamp the install will stand behind if anybody asks — is a question about people, not about rows. Delete the others by hand, then migrate again. `marketing:consent-integrity --repair` rebuilds the index alone once nothing is in the way, and refuses while anything is.

### Added — the migrations are finally tested against a database with data in it

This is the actual finding. Not the wrong order — the fact that no migration path in this addon was ever run over anything but empty tables, so a defect that only exists when rows are present had nowhere to be caught. Three releases went out green.

`tests/Migrations/` is a suite of its own, on a connection of its own, and it is in both `phpunit.xml` and `phpunit.mysql.xml`, because the failure behaves differently on each engine and one run cannot speak for the other.

It does not name the two migrations that were broken. It walks `database/migrations/` and runs the files one at a time, seeding every marketing table that exists before each one — so every migration in the addon meets rows written by an older schema, including migrations added long after this was written. `tests/Fixtures/released-migrations/` holds the migration sets as published in 1.2.1, 1.6.0 and 1.6.3, and the suite installs each of them, puts data in and upgrades forward: twelve sign-ups across five lists, two addresses on two lists each, one differing from another only by case, and every lifecycle state the double opt-in flow can leave behind.

The half-migrated install is not described from memory, it is produced: the suite runs the 1.6.3 migrations exactly as published, watches them die, confirms the consent unique is gone by writing a duplicate that the database accepts, and only then applies the current ones and requires the constraint back.

**Every check is behavioural.** "The migration ran" and "the constraint is there" are not the same statement, and mistaking one for the other is the whole defect. So nothing here asserts that `migrate` exited zero, or that an index of a given name exists. It writes the row the constraint is supposed to refuse and requires the database to refuse it.

Demonstrated rather than asserted: with the 1.6.3 file put back in place, four of the nine cases fail — on SQLite with the unique violation, on MySQL with ERROR 1072 and then the misleading `1060 Duplicate column name 'brand_id'` on the retry. The cases that keep passing are the fresh-install ones, which is exactly the coverage that existed before and exactly why none of this was found.

### Changed — the MySQL key-length probe can read the schema it is measuring

`tests/Unit/IndexKeyLengthTest.php` compiles the migrations through Laravel's MySQL grammar in pretend mode to measure index bytes without a server. Under `pretend()` a `select` returns nothing, so a migration that asks `Schema::hasColumn()` or `Schema::getIndexes()` before deciding what to build was being told the table is empty of everything — which, now that `2026_07_24_100001` branches on exactly those answers, would have had the probe measuring a schema no install ever holds.

It now runs two connections interleaved: the probe compiles the DDL through MySQL's grammar, and a real SQLite database one file behind answers every question the migrations ask about the current schema. Same measurements, on the schema that actually results.

## 1.6.3 — 2026-07-28

### Changed — the route parameter guard checks the rule, not a snapshot of the siblings

No defect in this addon, no route changed, and nothing in `src/` was touched. What changed is that 1.6.2's guard test was asserting something false.

That test carried a hand-written map of the names other installed packages bind application-wide, and it named `webhook`, `endpoint`, `rule` and `template` as claimed by `goldnead/statamic-webhook-manager` and `automation` as claimed by `goldnead/statamic-automations`. Webhook-manager renamed its four in its 1.7.0 and automations renamed its one in its 1.6.0. All five names are free. The entries were harmless — an entry for a name nobody binds matches nothing, which is why the suite stayed green — but a check that describes the world incorrectly is a check nobody can rely on, and correcting the five names would only have reset the clock on the same problem.

A snapshot of the siblings can only ever describe them as they are today. It says nothing about the addon that starts binding `{handle}` next month, which is exactly the case that hurts, and it has to be maintained by five repositories at once. What replaces it is the rule webhook-manager arrived at in its 1.7.0:

> **A `Route::bind()` is registered on the router, not on the package that calls it. Bind only names that unambiguously belong to your addon — specific enough that no sibling would reach for one by accident. Names you do *not* bind may stay as generic as they like: nothing resolves them, so nothing can be taken from anyone.**

That is a property of *this* package, so this package's own suite can enforce it without knowing anything about its neighbours.

`it binds only parameter names that belong to this addon` reads the `Route::bind()` calls out of this package's own `src/` — comments stripped, string literals only, and a call whose name is not a literal fails the test rather than escaping it — and requires every name found to match `marketing` + a capital. This addon binds nothing at all today, so the rule costs it nothing, which is precisely why it is worth pinning now: the binding that hurts is never the one somebody weighed, it is the one added later because binding by the entity's obvious name looked like the obvious thing to do.

`it does not swallow a sibling addon's generic route parameter` is the behavioural half. `tests/TestCase.php` now mounts stand-in routes for a sibling package — `{automation}`, `{rule}`, `{template}`, `{webhook}`, `{endpoint}`, `{handle}`, `{id}`, `{slug}`, `{record}`, each doing nothing but echoing its own value — and the test asserts every one answers with what it was given. They live in the bed rather than in the test body deliberately: a route added from inside a test body is shadowed by Statamic's `{segments?}` frontend catch-all and answers 404 whatever the bindings do, which would have made the check pass for the wrong reason.

Demonstrated rather than asserted: with a `Route::bind('handle', …)` added to a service provider in this family, the old three-test file stayed **green on all three**, while the new file fails three of its five and names `{handle}` in both directions — once as bound-but-not-ours, once as a sibling route answering 404 instead of its own value.

`1.6.2`'s first test is kept as it was: it pins that the CP bed mounts `SubstituteBindings`, without which no `Route::bind()` has any effect in tests and the whole file would pass for nothing. So is the check against `statamic/cms`, reduced to the ten CMS entity names it actually binds — that list is third-party, short and stable, and stays hand-kept for the same reason the sibling list could not.

**What deliberately did not change: `{handle}`, `{subscription}`, `{token}` and `{uuid}`. They are generic and they are staying. Renaming them would move text without removing any exposure, because they are not bound — nothing resolves them, so nothing can collide. The rule above is what protects them: a package that binds must bind a name of its own, and `handle` is nobody's own.**

## 1.6.2 — 2026-07-28

### Added — the suite can finally see route bindings

No defect in this addon. What is fixed is that the suite could not have found one, for a whole class of failure.

`Route::bind()` is registered on the router, not on a package. A binding one addon registers for `{rule}` or `{template}` applies to every route with that parameter name in every other addon installed beside it. `goldnead/statamic-leadhub` 1.8.0 shipped `/scoring/{rule}` while `goldnead/statamic-webhook-manager` binds `rule` to its own rule repository, and on the production hub, which has both, editing or deleting a scoring rule resolved against the wrong repository, returned 404, and reported nothing. A button that did nothing and said nothing, through a release.

**Why a green suite would not have found the same thing here.** `tests/TestCase.php` mounted the CP routes without `SubstituteBindings`. That middleware is part of Statamic's real CP middleware group and is the thing that actually applies a route binding — without it, every `Route::bind()` in the process was inert in this bed, including any a sibling addon registers. The failure was not under-tested, it was unobservable: no test written in this suite could have exhibited it. The middleware is now part of the CP route group here. Nothing in this addon uses implicit model binding — every routed controller method takes `string $handle` — so it changes no other behaviour, and the 147 tests that were green before are green after.

Demonstrated rather than asserted: with the middleware taken out again, the first case in the new `tests/Feature/RouteParameterCollisionTest.php` fails and everything else stays green.

### Added — the route parameter names are checked against the rest of the family

`tests/Feature/RouteParameterCollisionTest.php` reads this addon's own parameter names out of `routes/cp.php` and `routes/web.php` and checks them two ways.

The first is exact: a hand-maintained list of the names that packages installed beside this one bind application-wide, read off the running hub — `automation` from statamic-automations, `webhook` / `endpoint` / `rule` / `template` from statamic-webhook-manager, and the ten CMS entity names from statamic/cms. Using one of those is a live defect, and the test names the package that would swallow the route. Renaming `/{handle}/preview` to `/{template}/preview` makes it fail with exactly that sentence.

The second is a judgement call made explicit: `handle` and `token` are generic enough that a sibling could claim either tomorrow, so they are recorded in the test with their reason. A *new* generic parameter fails until somebody either renames it or writes down why it stays.

**What this cannot do.** A collision only exists once two packages are installed together, and no package can see its siblings from inside its own suite. The reserved list is a snapshot maintained by hand; it will not catch an addon that starts binding a name nobody binds today, and `handle` — used here for lists, campaigns and templates alike — is precisely such a name. The hub remains the only place the real answer is measurable. What the test does buy is that the next `{rule}` fails in the addon that introduces it, before it reaches a hub.

This addon's four parameters (`handle`, `subscription`, `token`, `uuid`) collide with nothing bound today.

## 1.6.1 — 2026-07-28

### Fixed — the consent unique was two thirds of the way to being unbuildable

`ms_brand_list_email_unique` spanned `(brand_id, list_handle, email_normalized)`.
Under utf8mb4 every character costs four bytes, so each `varchar(255)` costs
1020 and the index MySQL builds is **2048 of the 3072 InnoDB allows**. It
worked. It was also the addon's most important constraint — one address, one
list, one brand, one consent record — sitting one added column away from a
migration that fails with SQLSTATE 1071 — which is what kept two
`statamic-notifications` tables from ever being created on the production hub,
through four releases.

**Why a green suite did not find this.** The suite runs on in-memory SQLite,
and every mechanism in that paragraph is a MySQL mechanism. SQLite has no index
length limit, stores no fixed column widths (it accepts `varchar(255)` and
ignores the 255), and has no per-character byte cost to multiply. The migration
was not passing a test — there was no test for it to pass, because the
constraint it approaches does not exist in the engine the tests use. 136 green
tests and a schema whose limits were never once measured is not a contradiction;
it is the same blind spot in every addon in this family.

**Why the index was replaced rather than shortened.** A prefix index
(`list_handle(64)`) would have fit and would have been the smaller diff. It
would also have declared two lists whose handles share their first 64
characters to be one list — swapping a migration that fails loudly for consent
records that are quietly merged. Narrowing the columns themselves is worse
still: a handle is generated from a name nobody caps, and an address is not
ours to truncate.

`marketing_subscriptions` now carries a `uniqueness_key` — a SHA-256 of
`(list_handle, normalized email)`, maintained by the model on every save — and
the unique is `(brand_id, uniqueness_key)`, **264 bytes**. Every character of
both values is still covered, nothing is truncated, and `brand_id` stays a
column of the index rather than an ingredient of the hash, so the tenant
boundary remains legible in the schema and usable as a range. Two brands still
hold fully independent consent for the same address on the same list, which is
the guarantee the brand column exists for. `SubscriptionService::subscribe()`
looks a subscription up by the same key the index is built on, so the check and
the constraint can no longer disagree about what "already subscribed" means.

**Every other unique was measured too.** The widest remaining are the three
`(brand_id, handle)` uniques at 1028 bytes and the across-all-brands
`marketing_lists.handle` at 1020 — all under half the limit, which is now the
asserted rule rather than an accident. And none of them covers a nullable
column: a SQL unique does not constrain NULL, so an index over a nullable column
enforces nothing for exactly the rows it exists for. That is what let a whole
recipient type in notifications never have a uniqueness guarantee at all. It was
checked here and this addon does not have it — `uniqueness_key` is NOT NULL for
the same reason.

### Fixed — a rejected handle on an edit form was shown nowhere

1.5.3 made every mask render what the server sent back, and split the work in
two: keys with a field of their own are shown at that field, everything else in
a summary above the form. `handle` was on the first list — correct while
creating, where the handle input exists, and wrong on an update, where it is
`v-if="isCreating"` and therefore absent. A rejected handle was filtered out of
the summary as "already shown at its field" and had no field to be shown at. It
was rendered nowhere, which is exactly the failure 1.5.3 set out to end.

The campaign and template controllers validate `handle` through the same shared
validator on store and on update, so this was one changed payload away from
being reachable. The three edit pages now decide per key whether its field is
actually on screen, and anything without one falls through to the summary.

### Fixed — the last `Field` that sized itself with `flex-1`

The subscriber filter row still had `<Field class="flex-1 sm:max-w-xs">` for the
search box. That is the same trap 1.5.1 fixed one row above it: `flex-1` is
`flex: 1 1 0%`, Statamic's `Field` brings its own `min-w-0`, and together they
remove the floor that stops a column collapsing. `sm:max-w-xs` cannot help — a
max-width is not a floor, which is why the 1.5.0 attempt failed. It has the
explicit width the add-subscriber row uses.

### Added — a JavaScript test layer

`npm test` runs Vitest against the Control Panel components — **24 tests** over
the pages this release touched. Adopted from `statamic-webhook-manager` 1.6.0,
which established the shape: no second build chain, the existing `vite.config.js`
swaps the Statamic Vite plugin for the plain Vue plugin under `VITEST`, and
`tests/js/setup.js` installs the `__STATAMIC__` global the `@statamic/cms/*`
shims destructure at import time.

It is not backfilled coverage. It covers the classes of defect this round found:
that a rejected form says so at the field or in the summary and not nowhere,
that a `Field` never sizes itself with `flex-1`, and that the handful of places
where a stored `false` or a `0` has to survive the round trip still do —
`recipients: 0` reads as none rather than as unknown, and a list whose double
opt-in is explicitly off is not read as "use the default". Each of those is a
one-character edit away from being wrong and every existing test would have
stayed green.

Both fixes above were written against a failing test. Every guard was verified
by breaking the thing it guards and watching it go red.

### Added — the schema can be measured against MySQL, without MySQL

`tests/Unit/IndexKeyLengthTest.php` compiles the addon's own migration files
through Laravel's MySQL grammar in pretend mode — no server, no connection,
nothing to install in CI — and measures every index the way InnoDB would: total
key bytes, headroom against half the limit, and whether a unique covers a column
that may be NULL. It reads the real migration files, so it cannot drift from
them. Against the 1.6.0 schema it reports 2048 bytes and fails, which is the
check that was missing.

The whole suite can also be run against a real MySQL server:
`vendor/bin/pest -c phpunit.mysql.xml`. Same tests, `DB_DRIVER=mysql`. Both are
lifted from `statamic-notifications` 1.0.4.

### Migration

- `php artisan migrate`. The create-migrations are corrected too, so a new
  install never builds the wide index in the first place; that reaches nobody
  who already ran them, which is what the new migration is for.
- `2026_07_28_000002_rebuild_subscription_uniqueness_keys` adds the column,
  backfills it from the existing rows and swaps the index. It is idempotent and
  a no-op on a fresh install.
- No rows can be lost or merged. The new key is a pure function of the two
  columns the old unique already covered, and neither of them is nullable, so
  two rows cannot collide under the new index without having collided under the
  old one.

### Notes

- Suite green on both drivers: flat **147 passed + 7 skipped**, eloquent
  **146 passed + 8 skipped** (baseline 136 / 135). Plus **24** Vitest tests.
- Verified against **MySQL 8.4** as well as SQLite, which is the point of the
  exercise: `vendor/bin/pest -c phpunit.mysql.xml` — the same 147 passed and 7
  skipped.
- `tests/TestCase.php` now names its connection `testing` and honours
  `DB_DRIVER`. `EloquentUserCompatTest` pointed Statamic's user tables at the
  connection named `sqlite`, which was a second, empty in-memory database as
  soon as the suite's own connection was renamed; it follows the suite now.
- The first MySQL run turned up two test fixtures that only ever worked because
  SQLite is lenient, which is the whole argument for having the run: one wrote a
  41-character value into a `char(36)` column, and one attached a message to a
  subscription id that did not exist, across a foreign key SQLite does not
  enforce. Both are test-side; no production code was involved.

## 1.6.0 — 2026-07-28

### Added — the flat driver works under multi-brand

The plan was to remove this driver. Multi-brand was said to require eloquent
storage, because a YAML file carries no brand, so the flat driver looked like a
dead end that only kept people from the driver that works. Two findings turned
that around.

The first: **adriangoldner.com runs five real mailing lists on it.**
`content/marketing/lists/{newsletter,chorleitung,saenger,events,offers}.yaml`,
`MARKETING_DRIVER` unset, so the default. A removal would have stranded every
one of them, and there was nothing wrong with them.

The second is the one that made the work small. **The flat driver only ever
held definitions** — lists, campaigns, templates. `Subscription`, `Message` and
`MessageEvent` are Eloquent models with `HasBrand` in every driver, always were.
The consent data, the part that must never bleed across brands, was never in
those files. What was missing was not isolation of anything sensitive; it was
the definitions saying which brand they belong to.

**A brand is a directory, not a key in the file.** Under multi-brand:

```
content/marketing/acme/lists/newsletter.yaml
content/marketing/contoso/lists/updates.yaml
```

A `brand:` key inside the file was the alternative and was rejected. The handle
is the filename here, so a key would give every definition two identities that
can disagree, and reading one brand's lists would mean opening every other
brand's files to find out they are not yours. Worse, a missing or misspelt key
falls through to the default brand — a leak that looks like a typo. With a
directory the isolation is structural: a brand's read never opens another
brand's file, and being in the wrong place is visible in `ls` and in a diff.

**Nothing has to move for an install to keep working.** Files in the pre-1.6
layout are read as the default brand's — and as no other brand's, ever. A
single-brand install keeps writing there too, so its content directory looks
exactly as it did in 1.5. `php artisan marketing:migrate-flat-brands` moves
them into the brand directory once a second brand exists; `--dry-run` prints
the moves and touches nothing, `--brand=` picks the target. It only moves,
never overwrites and never deletes, refuses on conflict, and a second run finds
nothing to do. An update that opens to empty lists and a command that repairs
it afterwards was not an acceptable shape for this.

### Fixed — the public subscribe endpoint had no brand to find, in either driver

Every other public route derives its brand from a token: one token, one record,
one brand. A subscribe form carries no token. It carries a list handle, and
until now that was traced back to a brand through `MailingListRecord` — an
Eloquent model that does not exist in flat storage. On a flat multi-brand
install the endpoint therefore ran with no brand at all, the store failed
closed, and the list the form named did not exist. Every public sign-up, 404.

The lookup now goes through `HandleOwnership`, which answers for both drivers
— a query in one, a path in the other — and keeps the guarantees brand-context
established unchanged: two owners throw rather than being guessed between, no
owner sets no brand and leaves the response exactly as it was, and the brand is
always set explicitly so a long-lived worker cannot serve one visitor under the
previous visitor's brand.

### Fixed — list handles were unique per brand, which is the one thing they must not be

This is what the middleware rests on, and it was not true. The brand-scoping
migration turned `marketing_lists.handle` into a `(brand_id, handle)` unique —
correct for campaigns and templates, wrong for lists, because brand-context
states the precondition plainly: a column that is unique only *per brand* must
never be used to derive a brand from. Two brands could each own a list called
`newsletter`, and the next sign-up for that handle would raise
`AmbiguousBrandRecord` — the form dead in both brands at once, and no way to
tell from the outside which brand the visitor meant.

The across-all-brands unique is restored, and both drivers now enforce it
rather than assume it: the flat store refuses the write, and the control panel
asks first, so an editor gets a message at the handle field naming the brand
that holds it instead of a 500. An install that already has the same list
handle in two brands stops the migration with both names — that state already
breaks sign-ups and cannot be resolved by picking a winner.

### Fixed — `marketing:send-scheduled` sent nothing at all under multi-brand

A console run has no session, so no brand is current, and both drivers then
answer with nothing. The command printed "No campaigns due." every minute
forever while every scheduled campaign quietly missed its date — the silent
failure `RunsForEachBrand` (brand-context 1.3.0) exists for, still unfixed
here. It now walks every brand, with `--brand=` to restrict a run. Single-brand
installs run the body once, exactly as before.

### Why 1.6 and not 2.0

A major would have been right if this forced existing installs to act. It does
not. A single-brand flat install updates and keeps its layout, its paths and
its behaviour unchanged — the store writes to `content/marketing/lists/…` as
long as multi-brand is off, and the new command is only needed once a second
brand exists. adriangoldner.com pins `^1.0` and would not have received a 2.0;
receiving this is the point, because it is the install that stays on the
pre-1.6 layout and must keep working.

### Notes

- Suite green on both drivers: flat **136 passed + 7 skipped**, eloquent
  **135 passed + 8 skipped** (baseline 104 / 7). Every part was verified to
  fail without its implementation, by removing it and re-running.
- Cross-brand coverage is the bulk of it: two brands with their own lists,
  campaigns and templates seeing nothing of each other; a public sign-up
  landing in the brand that owns the list and not in the default one; an
  unknown handle setting no brand and not inheriting the previous request's;
  the pre-1.6 files readable by the default brand and invisible to every other;
  the migration losing nothing, refusing rather than overwriting, and being a
  no-op the second time.

## 1.5.3 — 2026-07-28

### Fixed — the rest of the control panel still swallowed every rejection

1.5.2 fixed the campaign form because that is where the reused-handle guard runs. The gap was never limited to that one form: no other page in this control panel rendered what the server sent back either. Creating a list, renaming a list, creating a template, adding a subscriber, sending a test mail, scheduling a send — every one of them answered a rejected input the same way. Nothing was written, nothing was said, and the button looked broken. That is worse than the bug a guard prevents, because a person who cannot see why their input was refused will try the same thing again.

Errors now appear **at the field they belong to**, using the `error` prop Statamic's `Field` component already has — the same thing LeadHub 1.5.0 does for its contact form, so the two addons behave alike. A summary above the form was the cheaper option and would have been the wrong one: the sender fields sit in a sidebar, and a red line at the top of the page does not tell you which of eleven inputs is the problem.

Not every rejection maps to an input. A test send refused because the campaign has no list arrives under a key no field carries. Those go into a collected block above the form, so nothing the server says can fall through the floor. Both paths, not one: a page that only had the summary would have hidden the field errors' location, and a page that only had field errors would have dropped everything else.

The three listing pages send nothing but delete requests, and the server currently has no rejection for a delete. They were wired up anyway, so that a delete guard added later is not silently swallowed a second time.

**Guarded structurally, not by a browser test.** There is no JS test runner in this addon and this release does not introduce one. Instead `CpValidationVisibilityTest` reads the page components: every function that submits must handle the rejection, every submitting page must have somewhere to put an unassignable error, and every field the controllers validate must be rendered somewhere. A form added without error handling fails the suite.

## 1.5.2 — 2026-07-27

### Fixed — validation errors were invisible in the campaign form

Found while photographing the 1.5.0 fix: the rejected handle worked exactly as intended, and the screen showed nothing at all. The request came back with errors, nothing was saved, and Save simply looked dead. A guard nobody can see is barely better than the silent wrong send it replaced, so the form now renders what came back.

The same gap exists elsewhere in this control panel — no page in it rendered validation errors — but only the campaign form is fixed here, because that is the one this release's guard runs in.

## 1.5.1 — 2026-07-27

### Fixed — the e-mail field fix in 1.5.0 did not work

1.5.0 replaced `flex-1` with `flex-1 min-w-56`, which was the right diagnosis and the wrong remedy: Statamic's `Field` brings its own `min-w-0`, and between two utilities of equal specificity the stylesheet order decides — so the column still computed to zero width and the neighbouring field still sat on top of it. Measured in a running control panel rather than reasoned about: 26 px before, 313 px after. The field now carries an explicit width, which is what its two neighbours already did.

## 1.5.0 — 2026-07-27

### Fixed — the public routes worked for nobody under multi-brand

Confirmation links, unsubscribe links and open/click tracking are opened without a session, so no brand was current and the fail-closed scope hid the very record the token pointed at. A subscription could never be confirmed and stayed pending forever; every unsubscribe link in every sent mail led to a 404; and tracking was the quiet one — the pixel returned 200 and the redirect returned 302 while nothing at all was stored, so campaign statistics sat at 0 % and nothing looked broken.

The brand now comes from the token, which belongs to exactly one record (`SetBrandFromRouteValue`, brand-context 1.4.0). Each column used for this carries a unique index across all brands; that is the precondition, and the lookup throws rather than guesses if it is ever violated. An unknown token still does exactly what it did before: nothing.

**Multi-brand requires the eloquent storage driver.** Flat-file lists live in YAML and carry no brand at all, so the public subscribe endpoint has nothing to derive one from.

### Fixed — one-click unsubscribe answered 419 to every mail provider

The CSRF exclusion on the RFC 8058 route named `ValidateCsrfToken`, but the class in the stack is `PreventRequestForgery` — Laravel renamed it, and excluding a name that is not there matches nothing silently. Gmail and Outlook call this endpoint themselves and read a 419 as a broken unsubscribe path, which is the kind of thing that costs deliverability. All known names are now listed.

### Fixed — reusing a campaign handle reported a send that never happened

Deleting a campaign leaves its delivery rows behind on purpose: they are the record of what went to whom. But a message is identified by campaign handle plus subscriber, so a new campaign on the same handle inherited them, skipped every recipient as already sent, finished instantly and reported success — with not one mail sent. Creating a campaign on a handle that already has delivery history is now refused, with an explanation. History is kept, and no send is ever claimed that did not happen.

### Fixed — an editor's addition was confirmed and asked to confirm at the same time

Adding a subscriber in the control panel deliberately bypasses double opt-in, but it did so *after* the subscription was written — by which time the confirmation mail was already on its way. The person was set to subscribed and asked to confirm the same thing. The decision now happens before writing (`skip_confirmation`); public sign-ups are untouched.

### Fixed — the e-mail field in "add subscriber" was unusable with a mouse

`flex-1` alone gave it a flex-basis of zero, so it collapsed to a sliver its neighbour overlapped.

## 1.1.0 — 2026-07-03

### Added — send to segment

- **Campaign audience narrowing via LeadHub segments.** A campaign can now target an optional **segment** in addition to its list. At send time the audience is `subscribed list members ∩ LeadHub::segmentMemberIds(handle)`, resolved live. The segment only ever *narrows*: consent is always taken from the list subscription, so a segment member who is not a subscribed list member (or who unsubscribed) never receives the campaign, and a subscriber with no linked LeadHub contact is excluded when a segment is set. No segment = the whole list, exactly as before (**backward compatible**).
- **Graceful degradation.** The facade call is guarded with `method_exists(LeadHub::getFacadeRoot(), 'segmentMemberIds')`. If the installed LeadHub predates segments, the filter is ignored (whole-list send) with a single logged warning, and the CP segment picker hides itself — no fatals.
- **CP segment selector.** The campaign form shows a segment dropdown (only when segments are available) with a live member count next to each option.
- **`segment_handle`** added to the campaign schema/data/repositories (eloquent + flat).

### Requirements

- Requires `goldnead/statamic-leadhub` **^1.1** (for the segments API). Merges after LeadHub v1.1.0 is tagged.

### Notes

- Suite green on both drivers: flat **74 passed + 7 skipped**, eloquent **73 passed + 8 skipped** (baseline 66 + 7). New coverage: intersection, consent precedence (segment member not subscribed / unsubscribed segment member never receives), no-linked-contact exclusion, backward compatibility, and graceful degradation when LeadHub lacks segments.

## 1.0.1 — 2026-07-02

### Fixed

- **Eloquent-users compatibility.** The CP base controller called Statamic-only methods (`hasPermission()`, `isSuper()`) on the raw authenticated user. On sites using the eloquent users repository the auth user is a plain model (e.g. `App\Models\User`), so every Marketing CP page crashed with a `BadMethodCallException`. Permission checks now go through Laravel's Gate (`$user->can()`, which Statamic wires up via `Gate::after` for both user drivers). Regression-tested with `statamic.users.repository=eloquent` and a plain `Authenticatable` model.

## 1.0.0 — 2026-07-02

Initial release.

- Boot-order regression tests for the sibling-addon bridges: deferred
  app->booted() registration with trailing retry, no-mark-booted while the
  sibling binding is absent, and idempotent re-boot (mirrors the LeadHub
  fix from statamic-leadhub@9fd6d6a).

- Mailing lists with per-list double opt-in and public subscribe endpoint
  (honeypot-guarded) plus `{{ marketing:subscribe }}` Antlers tag.
- Campaigns with Antlers content, reusable email templates, preview, test
  send, scheduling (`marketing:send-scheduled`), and queued batch delivery
  with optional throttling.
- Open pixel + signed click tracking, per-campaign reports, per-recipient
  message log.
- Tokenized unsubscribe pages and RFC 8058 one-click unsubscribe headers,
  optional global opt-out.
- LeadHub integration (hard dependency): contact upsert + timeline events on
  subscribe/unsubscribe, `list:{handle}` contact tags, opt-out on hard
  bounces/complaints.
- ESP feedback processing (generic/Mailgun/Postmark) — exposed as the
  `marketing.process_esp_event` inbound action when statamic-webhook-manager
  is installed; marketing events double as outbound webhook triggers.
- statamic-automations integration: `marketing.subscribed` /
  `marketing.unsubscribed` / `marketing.campaign_sent` triggers and
  `marketing.subscribe` / `marketing.unsubscribe` / `marketing.send_campaign`
  actions.
- Dual storage for definitions: flat YAML under `content/marketing/`
  (default) or Eloquent (`MARKETING_DRIVER=eloquent`); runtime data always in
  `marketing_*` tables.
- Control Panel: Dashboard, Lists (incl. subscriber management), Campaigns
  (composer + report), Templates — Inertia + Vue 3 with Statamic UI
  components, English and German translations.
