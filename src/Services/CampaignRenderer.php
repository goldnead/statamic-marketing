<?php

namespace Goldnead\Marketing\Services;

use Carbon\CarbonImmutable;
use Goldnead\EmailTemplates\Facades\EmailTemplates;
use Goldnead\Marketing\Contracts\Repositories\EmailTemplateRepository;
use Goldnead\Marketing\Data\Campaign;
use Goldnead\Marketing\Data\EmailTemplate;
use Goldnead\Marketing\Data\MailingList;
use Goldnead\Marketing\Http\Controllers\RatingController;
use Goldnead\Marketing\Mail\CampaignMail;
use Goldnead\Marketing\Models\Message;
use Goldnead\Marketing\Models\Rating;
use Goldnead\Marketing\Models\Subscription;
use Goldnead\Marketing\Support\LayoutBlocks;
use Goldnead\Marketing\Support\PreferenceLink;
use Goldnead\Marketing\Support\PublicIssueHtml;
use Goldnead\Marketing\Support\RenderedMail;
use Goldnead\Marketing\Support\StatamicReferences;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Statamic\Facades\Antlers;

/**
 * Renders a campaign for one recipient: Antlers-parses the campaign content,
 * wraps it in the template layout, injects the unsubscribe URL, rewrites
 * links to signed click-tracking redirects, and appends the open pixel.
 */
class CampaignRenderer
{
    public function __construct(
        protected EmailTemplateRepository $templates,
        protected PreferenceLink $links,
    ) {}

    /**
     * @param  Subscription|null  $subscription  null renders a preview with sample data.
     * @param  Message|null  $message  when given (a real send), tracking is applied.
     */
    /**
     * @param  string|null  $sequenceUuid  Die Automation, aus der diese Mail
     *                                     kommt. Nur gesetzt, wenn ein
     *                                     Automations-Knoten sendet — nur dann
     *                                     gibt es eine Serie, aus der man
     *                                     aussteigen koennte.
     */
    public function render(
        Campaign $campaign,
        MailingList $list,
        ?Subscription $subscription = null,
        ?Message $message = null,
        ?string $sequenceUuid = null,
        array $extraVariables = [],
    ): RenderedMail {
        return $this->build($campaign, $list, $subscription, $message, archive: false, sequenceUuid: $sequenceUuid, extraVariables: $extraVariables);
    }

    /**
     * The public web version of a campaign: the same mail, with nobody in it.
     *
     * It goes through the same pipeline as a send rather than beside it. A
     * second renderer would be a second answer to "what does this campaign look
     * like", and the two would drift on the first template change — the web
     * version would then stop being the newsletter it claims to archive.
     *
     * Two things are true of this call and of nothing else:
     *
     *  - **there is no message**, so `rewriteLinks()` and `appendOpenPixel()`
     *    are never reached. That is not a convenience, it is the point. An
     *    open in the archive is not an open of the e-mail, and a click counted
     *    without a recipient behind it would be added to a campaign's rate as
     *    if somebody who received the mail had clicked. The number would go up
     *    and mean less.
     *  - **there is no subscriber**, so every personalisation variable resolves
     *    to something neutral rather than to a stranger's data or to a blank.
     *    See {@see archiveVariables()}.
     */
    public function renderForArchive(Campaign $campaign, MailingList $list): RenderedMail
    {
        return $this->build($campaign, $list, null, null, archive: true);
    }

    /**
     * The campaign text alone, rendered with nobody in it: no layout around
     * it, so no footer, no self-service links and no postal line, and no
     * message, so no tracking. For a site that shows an issue in its own page
     * ({@see PublicIssues}) rather than as the
     * mail document {@see renderForArchive()} returns.
     *
     * Same variables as the archive, so a greeting resolves to the neutral
     * word. What a campaign author wrote into the text itself that is meant
     * for one reader (a `{{ unsubscribe_url }}` link) is still in the result;
     * removing it is {@see PublicIssueHtml}'s job.
     */
    public function renderContentForArchive(Campaign $campaign, MailingList $list): string
    {
        $variables = $this->archiveVariables($campaign, $list, $campaign->subject);
        $variables += $this->ratingVariables(null, null);
        $variables['preheader'] = $this->parse((string) ($variables['preheader'] ?? ''), $variables);

        return StatamicReferences::toAbsoluteUrls(
            $this->parse($this->expandBlockPlaceholders($campaign, $variables), $variables)
        );
    }

    /**
     * The mail as one named person would read it, for a look and for nothing else.
     *
     * Like {@see renderForArchive()} there is no message, so no link is
     * rewritten to a tracking address and no open pixel is added, and there is
     * no subscription behind it: the self-service links stay inert (`#`). Unlike
     * the archive the person's own words stand in the mail: `email`,
     * `first_name`, `last_name` and `name`, offered a second time under
     * `subscriber.*` like in a real send. The caller is a dry run (the
     * automations map), which asks the mail of a step without sending, storing or
     * counting anything.
     *
     * @param  array<string, mixed>  $person  `email`, `first_name`, `last_name`, `name`; what is missing stays empty
     * @param  array<string, mixed>  $extraVariables  as in {@see render()}
     */
    public function renderForPreview(Campaign $campaign, MailingList $list, array $person = [], array $extraVariables = []): RenderedMail
    {
        return $this->build($campaign, $list, null, null, archive: false, extraVariables: $extraVariables, person: $person);
    }

    /**
     * Die Vorlage, wie sie beim Versand steht: das Layout mit eingesetztem
     * Kampagnentext, alle uebrigen `{{ … }}` unangetastet.
     *
     * Fuer den Versand-Schnappschuss, und bewusst nicht {@see render()}. Was
     * `render()` liefert, gehoert einem Empfaenger: signierte
     * Selbstbedienungs-Links, umgeschriebene Klicks, Zaehlpixel. Davon darf
     * nichts in eine Tabelle, die genau deshalb ohne Frist und ohne
     * Loeschkonzept auskommt, weil kein personenbezogener Text darin steht.
     *
     * Zwei Schritte aus {@see build()} kommen mit, einer nicht:
     *
     *  - Der Kampagnentext wird eingesetzt, denn ohne ihn haelt der
     *    Schnappschuss einen leeren Rahmen fest.
     *  - Die Anschriftenzeile kommt mit. Sie ist Pflichtangabe nach § 5 DDG
     *    und stand in jeder Mail, die rausging.
     *  - Der Selbstbedienungs-Fuss kommt **nicht** mit. Er traegt die
     *    signierten Adressen einer bestimmten Person.
     *
     * Ersetzt wird per Ausdruck statt per Antlers: Antlers wuerde alle
     * uebrigen Platzhalter mit aufloesen, und die sollen stehen bleiben.
     */
    public function templateAtSendTime(Campaign $campaign): string
    {
        $layout = $this->bringsOwnDocument($campaign)
            ? '{{ content }}'
            : $this->resolveTemplateHtml($campaign->templateHandle);

        // Callback statt Ersatz-String: ein `$` oder `\` im Kampagnentext waere
        // sonst eine Rueckwaertsreferenz und wuerde stillschweigend etwas
        // anderes einsetzen als das, was geschrieben wurde.
        //
        // Der optionale Teil hinter dem Namen faengt die Antlers-Schreibweise
        // mit Modifier (`{{ content|raw }}`) mit ab. Ohne ihn bliebe der
        // Platzhalter stehen und der Schnappschuss haette den Kampagnentext
        // verloren — und zwar lautlos, weil `build()` ihn ueber Antlers
        // aufloest und die Mail deshalb richtig aussieht.
        $html = preg_replace_callback(
            '/\{\{\s*content\s*(?:\|[^}]*)?\}\}/',
            fn () => $campaign->content,
            $layout,
        );

        return $this->ensurePostalLine(is_string($html) ? $html : $layout);
    }

    protected function build(
        Campaign $campaign,
        MailingList $list,
        ?Subscription $subscription,
        ?Message $message,
        bool $archive,
        ?string $sequenceUuid = null,
        array $extraVariables = [],
        ?array $person = null,
    ): RenderedMail {
        // Resolved before anything is parsed, because the subject is also a
        // template variable — a body that prints `{{ subject }}` must show the
        // line this recipient actually received, not the campaign's default.
        $subjectTemplate = $this->subjectFor($campaign, $message);

        $variables = $archive
            ? $this->archiveVariables($campaign, $list, $subjectTemplate)
            : $this->variables($campaign, $list, $subscription, $subjectTemplate, $sequenceUuid);

        // A preview shows a person's words in HTML, and a name typed into a form is not markup: escaped here, like the
        // values a run adds below. The subject is text and gets them as they are (see the end of this method).
        if ($person !== null) {
            $variables = $this->withSubscriberAlias(array_merge($variables, array_map(fn (string $value): string => e($value), $this->previewPerson($person))));
        }

        $variables += $this->ratingVariables($subscription, $message);

        /*
         * Last, and through `+=`: whatever the renderer already knows wins.
         *
         * Antlers prints a variable as it finds it. The values come out of an
         * automation run (a product title, a name typed into a form), so in the
         * HTML they are escaped here. The subject and the plain-text part are
         * not HTML and get the same values as they are; `$plainVariables` is
         * that second set.
         */
        $added = array_diff_key($this->extraVariables($extraVariables), $variables);
        $variables += array_map(fn (string $value): string => e($value), $added);
        $plainVariables = array_merge($variables, $added);

        // Vor allem anderen: Statamics interne Verweise in echte Adressen.
        // Bard speichert ein im CP eingefuegtes Bild als
        // `statamic://asset::…`, und das geht sonst woertlich in die Mail —
        // ein kaputtes Bild in jedem Postfach. Siehe StatamicReferences.
        // The preheader is a template too (`{{ event:venue }}, {{ event:time }}`),
        // and the layout prints it as a value — parsed here, once.
        $variables['preheader'] = $this->parse((string) ($variables['preheader'] ?? ''), $variables);

        $content = StatamicReferences::toAbsoluteUrls(
            $this->parse($this->expandBlockPlaceholders($campaign, $variables), $variables)
        );

        // A campaign without a template that brings a whole document is the mail
        // already. The built-in layout around it would nest two documents.
        $templateHtml = $this->bringsOwnDocument($campaign)
            ? '{{ content }}'
            : $this->resolveTemplateHtml($campaign->templateHandle);

        $html = $this->parse($templateHtml, array_merge($variables, ['content' => $content]));
        $text = $this->textPart(
            $this->bringsOwnDocument($campaign) ? '' : $content,
            $html,
            $campaign->templateHandle,
            $plainVariables,
        );
        $html = $this->ensurePreheader(
            $html,
            $this->bringsOwnDocument($campaign) ? $campaign->content : $templateHtml,
            (string) $variables['preheader'],
        );

        $html = $this->ensureSelfServiceFooter($html, $variables, $subscription);

        // Our address does not stand under somebody else's mail. Whoever keeps
        // such a list puts the customer's own into the content.
        if (! $list->separate) {
            $html = $this->ensurePostalLine($html);
        }

        if ($message) {
            // Before click tracking, so the counter wraps the login link and
            // forwards to it: the click is counted and the reader is logged in.
            [$html, $text] = $this->withAutoLogin($html, $text, $subscription);

            if (config('marketing.tracking.clicks', true)) {
                $html = $this->rewriteLinks($html, $message, $this->selfServiceUrls($subscription));
            }

            if (config('marketing.tracking.opens', true)) {
                $html = $this->appendOpenPixel($html, $message);
            }
        }

        $subjectVariables = $person !== null
            ? $this->withSubscriberAlias(array_merge($variables, $this->previewPerson($person)))
            : $variables;

        $subject = $this->parse($subjectTemplate, array_merge($subjectVariables, $added));

        return new RenderedMail(
            subject: $subject,
            html: $html,
            text: $text,
            unsubscribeUrl: $variables['unsubscribe_url'],
            oneClickUnsubscribeUrl: $variables['one_click_unsubscribe_url'],
            separateList: $list->separate ? $list : null,
        );
    }

    /** Is the content a complete HTML document, with no template named to put around it? */
    protected function bringsOwnDocument(Campaign $campaign): bool
    {
        return ($campaign->templateHandle ?? '') === ''
            && preg_match('/\A\s*(?:<!doctype\s+html|<html[\s>])/i', $campaign->content) === 1;
    }

    /**
     * The variables a caller adds to one send, cleaned up.
     *
     * Only names Antlers can print as a plain variable and only text: a value
     * that is an array or an object has no single way to appear in a mail, and
     * guessing one would put `Array` into somebody's inbox. The caller of a
     * template send is an automation node whose values come out of a run, so
     * nothing here is trusted to be tidy.
     *
     * `content` is reserved on top of the built-in names: it is set after
     * these are merged, and a variable that silently loses to it would be a
     * puzzle for whoever wrote it.
     *
     * @param  array<mixed>  $extra
     * @return array<string, string>
     */
    protected function extraVariables(array $extra): array
    {
        $clean = [];

        foreach ($extra as $name => $value) {
            if (! is_string($name) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1 || $name === 'content') {
                continue;
            }

            if (is_scalar($value) || $value === null) {
                $clean[$name] = (string) $value;
            }
        }

        return $clean;
    }

    /**
     * `{{ rating_good_url }}`, `{{ rating_ok_url }}` und `{{ rating_bad_url }}`:
     * die Ein-Klick-Bewertung fuer den Mailfuss.
     *
     * Drei Faelle, und nur der erste schreibt je eine Stimme:
     *  - **Eine Zustellung:** signierte Links auf diese Zustellung.
     *  - **Ein Testversand** (Abonnement mit dem Token `test-preview`, keine
     *    Zustellung): signierte Links, die dieselben Seiten zeigen und nichts
     *    speichern. Ein toter Link prueft nicht, ob die Seite stimmt, ein
     *    funktionierender wuerde die Auswertung der echten Ausgabe verfaelschen.
     *  - **Alles andere** (Vorschau im CP, Webarchiv): `#`, wie beim
     *    Abmelde-Link ohne Abonnement.
     *
     * @return array<string, string>
     */
    protected function ratingVariables(?Subscription $subscription, ?Message $message): array
    {
        $uuid = match (true) {
            $message !== null => $message->uuid,
            $subscription?->token === RatingController::PREVIEW => RatingController::PREVIEW,
            default => null,
        };

        $variables = [];

        foreach (Rating::CHOICES as $choice) {
            $variables['rating_'.$choice.'_url'] = $uuid === null || ! Route::has('marketing.rate')
                ? '#'
                : URL::signedRoute('marketing.rate', ['uuid' => $uuid, 'marketingChoice' => $choice]);
        }

        return $variables;
    }

    /**
     * `{{ terminkasten }}` and `{{ weitere_termine }}` in the campaign text:
     * the box and the list, at that place, so text can stand before and after
     * them — as in the ANDERS mail, where the box sits between the invitation
     * and the greeting. A placeholder on a line of its own (`<p>…</p>`) takes
     * the whole paragraph with it; a table inside a `<p>` is not HTML.
     *
     * Styled like the layout's own block of the same kind when the layout is
     * built from blocks (colours, sizes, labels), and in the theme otherwise.
     * When the text places one, the layout's fixed copy steps aside
     * (`terminkasten_in_content`), so a mail never shows the box twice.
     *
     * Replaced by Antlers markup, not by finished HTML: the content is parsed
     * right after this with the same variables, so `event` and `more_events`
     * fill it exactly as they fill the layout's blocks.
     *
     * @param  array<string, mixed>  $variables
     */
    protected function expandBlockPlaceholders(Campaign $campaign, array &$variables): string
    {
        $content = $campaign->content;

        if (! str_contains($content, 'terminkasten') && ! str_contains($content, 'weitere_termine')) {
            return $content;
        }

        $blocks = [];
        $layout = $campaign->templateHandle ? $this->templates->find($campaign->templateHandle) : null;

        foreach ($layout === null ? [] : $layout->blocks as $block) {
            $type = (string) ($block['type'] ?? '');

            if ($type !== '' && ! isset($blocks[$type])) {
                $blocks[$type] = $block;
            }
        }

        $compiler = app(BlockLayoutCompiler::class);
        $markup = [
            'terminkasten' => fn () => $compiler->eventBoxInline($blocks[LayoutBlocks::SET_EVENT_BOX] ?? []),
            'weitere_termine' => fn () => $compiler->moreEventsInline($blocks[LayoutBlocks::SET_MORE_EVENTS] ?? []),
        ];

        foreach ($markup as $name => $build) {
            $pattern = '~<p[^>]*>\s*\{\{\s*'.$name.'\s*\}\}\s*</p>|\{\{\s*'.$name.'\s*\}\}~';

            if (preg_match($pattern, $content) !== 1) {
                continue;
            }

            $html = $build();
            $content = (string) preg_replace_callback($pattern, fn () => $html, $content);
            $variables[$name.'_in_content'] = true;
        }

        return $content;
    }

    /** The campaign's web version, or the empty string. */
    protected function webUrl(Campaign $campaign): string
    {
        if (! $campaign->inArchive || ! config('marketing.archive.enabled', false)
            || ! Route::has('marketing.archive.show')) {
            return '';
        }

        return route('marketing.archive.show', ['marketingCampaign' => $campaign->handle]);
    }

    /**
     * The preheader where an inbox reads it: the first text of the body,
     * hidden. Layouts that print `{{ preheader }}` themselves (the block
     * layouts do, hidden and as a top line) are left alone; for every other
     * one — the built-in fallback, a hand-written layout — it is put in right
     * after `<body>`, or at the very start when there is no body tag.
     */
    protected function ensurePreheader(string $html, string $templateHtml, string $preheader): string
    {
        if (trim($preheader) === '' || preg_match('/\{\{\s*preheader\s*[}|]/', $templateHtml) === 1) {
            return $html;
        }

        $hidden = '<div style="display:none;max-height:0;max-width:0;overflow:hidden;mso-hide:all;opacity:0;">'
            .htmlspecialchars($preheader, ENT_QUOTES, 'UTF-8', false).'</div>';

        $count = 0;
        $html = (string) preg_replace('~(<body[^>]*>)~i', '$1'.str_replace('$', '\$', $hidden), $html, 1, $count);

        return $count === 1 ? $html : $hidden.$html;
    }

    /**
     * Resolve the layout HTML for a campaign's template reference.
     *
     * A campaign whose template reference answers to nothing still goes out, in
     * the built-in layout. That is right for a broadcast: the content is the
     * mail, the template is the frame around it, and refusing to send a written
     * campaign because a layout handle was renamed would be the more damaging
     * failure. {@see findTemplateHtml()} is the same lookup without that
     * fallback, for the caller where the template *is* the mail.
     */
    protected function resolveTemplateHtml(?string $handle): string
    {
        $html = ($handle !== null && $handle !== '') ? $this->findTemplateHtml($handle) : null;

        if ($html === null && $handle !== null && $handle !== '') {
            /*
             * Der Rueckfall ist richtig — aber lautlos war er falsch.
             *
             * Ein Vorlagen-Handle loest aus zwei Gruenden nicht auf: er wurde
             * umbenannt, oder die Zeile ist weg (CP-Loeschung, Sicherung von
             * vor dem Anlegen). Beides sieht am Ergebnis gleich aus, und beides
             * tauscht das Layout einer laufenden Strecke aus, ohne dass jemand
             * es merkt. Die Zeile hier ist der Unterschied zwischen "faellt
             * beim naechsten Blick ins Log auf" und "faellt gar nicht auf".
             */
            Log::warning('[marketing] Campaign template ['.$handle.'] does not resolve; the built-in fallback layout was used. Check that the template still exists.');
        }

        return $html ?? EmailTemplate::fallback()->html;
    }

    /**
     * Das zweite Netz: keine Werbemail ohne Anbieterkennzeichnung.
     *
     * {@see ensureSelfServiceFooter()} haengt nur an, wenn die Vorlage gar
     * keinen Selbstbedienungs-Weg enthaelt. Das mitgelieferte Ersatzlayout hat
     * einen Abmeldelink — und **keine Anschrift**. Damit rutschte genau die
     * Kombination durch, die im deutschen Recht nicht durchrutschen darf:
     * Werbepost mit Ausweg, aber ohne Pflichtangabe.
     *
     * Die beiden Pruefungen sind deshalb getrennt. Eine Vorlage kann den Link
     * haben und die Anschrift nicht.
     *
     * Die `text/plain`-Fassung bekommt die Zeile aus der Mailable, die sie an
     * `marketing::mail.text` durchreicht. Hier stand bis 2.23.1, sie sei „nie
     * betroffen" gewesen — das war falsch: die Ansicht bekam sie nirgends her,
     * und auf staging trug am 18.09.2026 kein einziger Textteil eine Anschrift.
     *
     * Ist keine Zeile konfiguriert, passiert nichts — ein Addon kann die
     * Anschrift seines Betreibers nicht erfinden, und eine erfundene waere
     * schlimmer als keine.
     *
     * Aufgeloest statt gelesen: ein fester Config-Wert waere fuer eine Marke
     * richtig und fuer sechs in einem Prozess falsch — dieselbe Fehlerklasse,
     * die die Absenderidentitaet schon hatte. Siehe {@see PostalLineResolver}.
     */
    protected function ensurePostalLine(string $html): string
    {
        $zeile = app(\Goldnead\Marketing\Contracts\PostalLineResolver::class)->line();

        if ($zeile === '') {
            return $html;
        }

        // Schon da? Dann hat die Vorlage ihre Pflicht getan.
        if (str_contains(strip_tags($html), $zeile)) {
            return $html;
        }

        $block = sprintf(
            '<div style="margin:0;padding:0 32px 24px;font-family:Arial,Helvetica,sans-serif;'
            .'font-size:12px;line-height:1.55;color:#78716C;text-align:center;">%s</div>',
            nl2br(e($zeile)),
        );

        $pos = strripos($html, '</body>');

        return $pos === false
            ? $html.$block
            : substr($html, 0, $pos).$block.substr($html, $pos);
    }

    /**
     * The layout HTML a template reference actually resolves to, or null when
     * nothing answers to it.
     *
     * When the optional email-templates addon is installed, a managed
     * `email_templates` entry with a matching slug wins; the marketing template
     * repository is the caller-supplied fallback (entry wins, file fallback).
     * When the addon is absent, or the slug resolves to neither an entry nor a
     * repository template, only the repository is consulted. Raw legacy handles
     * therefore keep resolving exactly as before — existing campaigns never
     * break.
     *
     * Null is the answer this method exists for. A template-mode send names its
     * template and has no content of its own, so quietly substituting the
     * built-in layout would deliver an empty mail under a subject a reader
     * recognises. The caller has to be able to tell the difference between "the
     * template says this" and "there is no such template", and only an
     * unfalsified lookup can tell it.
     */
    public function findTemplateHtml(string $handle): ?string
    {
        if ($handle === '') {
            return null;
        }

        if (static::emailTemplatesInstalled()) {
            $resolved = EmailTemplates::resolve(
                $handle,
                function (string $slug): ?array {
                    $template = $this->templates->find($slug);

                    // `branded => false`: the template file is a complete layout
                    // with its own header and footer, email-templates must not
                    // frame it in the host's branded shell a second time.
                    return $template ? ['html' => $template->html, 'name' => $template->name, 'branded' => false] : null;
                },
            );

            if ($resolved !== null && $resolved->body !== '') {
                return $resolved->body;
            }
        }

        return $this->templates->find($handle)?->html;
    }

    /**
     * The plain text written on a managed email-templates entry, or null when
     * the entry has none (or the slug resolves to something else).
     */
    protected function findTemplatePlainText(?string $handle): ?string
    {
        if ($handle === null || $handle === '' || ! static::emailTemplatesInstalled()) {
            return null;
        }

        $resolved = EmailTemplates::resolve($handle);

        if ($resolved === null || ($resolved->source ?? 'entry') !== 'entry') {
            return null;
        }

        $plain = trim((string) ($resolved->plainText ?? ''));

        return $plain === '' ? null : $plain;
    }

    /**
     * Is `goldnead/statamic-email-templates` installed?
     *
     * `class_exists` on the facade class itself, which is an ordinary class and
     * answers honestly. Note that `method_exists()` on a facade does not: every
     * call it is asked about goes through `__callStatic` and is not declared,
     * so it reports false for methods that work perfectly well.
     */
    public static function emailTemplatesInstalled(): bool
    {
        return class_exists(EmailTemplates::class);
    }

    /**
     * Subject and preheader as a reader will see them, without rendering the
     * mail around them — for a listing row or a summary, where the whole
     * layout would be paid for and thrown away.
     *
     * Same variables as {@see render()}, so `{{ event:city }}` resolves from
     * the child's own term; no subscriber, so personal variables are empty.
     *
     * @return array{subject: string, preheader: string}
     */
    public function headline(Campaign $campaign, MailingList $list): array
    {
        $variables = $this->variables($campaign, $list, null);

        return [
            'subject' => $this->parse($campaign->subject, $variables),
            'preheader' => $this->parse((string) $campaign->preheader, $variables),
        ];
    }

    /**
     * @param  string|null  $subjectTemplate  the subject this particular
     *                                        recipient is getting, which for an
     *                                        A/B campaign is not necessarily
     *                                        `$campaign->subject`. Optional so
     *                                        existing callers of this public
     *                                        method keep their meaning.
     * @return array<string, mixed>
     */
    public function variables(
        Campaign $campaign,
        MailingList $list,
        ?Subscription $subscription,
        ?string $subjectTemplate = null,
        ?string $sequenceUuid = null,
    ): array {
        // Two links, one resolver. `unsubscribe_url` is what a person clicks,
        // so it goes wherever the preference page currently lives — the
        // preference-centre addon when installed, marketing's own unsubscribe
        // otherwise. The one-click URL is what a mail provider POSTs for the
        // RFC 8058 header and stays on marketing unconditionally. See
        // Support/PreferenceLink.
        // A list kept for somebody else has no place among the installation's own
        // preferences, so its link leads to marketing's page as well.
        $unsubscribeUrl = match (true) {
            $subscription === null => '#',
            $list->separate => $this->links->oneClick($subscription->token),
            default => $this->links->manage($subscription->token),
        };
        $oneClickUrl = $subscription ? $this->links->oneClick($subscription->token) : '#';

        $firstName = $subscription?->first_name;
        $lastName = $subscription?->last_name;

        return $this->withSubscriberAlias([
            'email' => $subscription?->email ?? 'preview@example.com',
            'first_name' => $firstName ?? '',
            'last_name' => $lastName ?? '',
            'name' => trim(($firstName ?? '').' '.($lastName ?? '')) ?: ($subscription?->email ?? ''),
            'unsubscribe_url' => $unsubscribeUrl,
            'one_click_unsubscribe_url' => $oneClickUrl,

            /*
             * Der Ausstieg aus DIESER Serie, ohne alles abzubestellen.
             *
             * Leer, wenn die Mail nicht aus einer Automation kommt — eine
             * Kampagne ist keine Serie, und ein Link, der "diese Serie
             * abbestellen" verspricht und den Newsletter beendet, waere eine
             * Falle. Den Weg kennt das Automations-Addon, nicht dieses hier;
             * fehlt es, bleibt der Wert leer.
             */
            'sequence_unsubscribe_url' => $this->sequenceUnsubscribeUrl($sequenceUuid, $subscription),
            'subject' => $subjectTemplate ?? $campaign->subject,
            'preheader' => $campaign->preheader ?? '',
            // "Im Browser lesen": the public web version, where this campaign
            // has one — the archive switched on and the campaign released to
            // it. Empty otherwise, and the link is then not printed.
            'web_url' => $this->webUrl($campaign),
            'campaign' => [
                'handle' => $campaign->handle,
                'name' => $campaign->name,
            ],
            'list' => [
                'handle' => $list->handle,
                'name' => $list->name,
            ],
            'event' => $this->eventVariables($campaign),
            'more_events' => $this->moreEventsVariables($campaign),
        ]);
    }

    /**
     * Der Termin dieser Mail, als `{{ event:city }}` und Geschwister.
     *
     * Auf einem Kind der Serie ist es die Momentaufnahme aus `meta['event']`,
     * die der Sync beim Anlegen eingefroren hat — die Stadt steht darin, wie
     * sie war, nicht wie sie heute ist. Auf der Vorlage selbst (und nur dort)
     * gibt es keinen Termin; eine Vorschau braucht trotzdem etwas zum
     * Ansehen, also stehen dort die Beispielwerte, die der Editor unter
     * `meta['series']['preview_event']` hinterlegen kann, sonst ein festes
     * Beispiel. Alles andere — jeder normale Versandsfall ohne Terminbezug —
     * bekommt ein leeres Array, und Antlers löst `{{ event:… }}` zum leeren
     * String auf, genau wie jede andere unbekannte Variable.
     *
     * @return array<string, mixed>
     */
    protected function eventVariables(Campaign $campaign): array
    {
        $event = (array) ($campaign->meta['event'] ?? []);

        if ($event !== []) {
            return $event;
        }

        if ($campaign->series === null && ! $campaign->isSeries()) {
            return [];
        }

        $preview = (array) ($campaign->meta['series']['preview_event'] ?? []);

        if ($preview !== []) {
            return $preview;
        }

        // Zwei Wochen ab heute, abends — die Gestalt eines Konzertabends,
        // nicht der heutige Nachmittag.
        $start = CarbonImmutable::now()->addDays(14)->setTime(19, 0);

        return self::sampleEvent($start, 'Ulm', 'Beispielhalle', '89077');
    }

    /**
     * The later terms nearby a series mail lists (`{{ more_events }}`): the
     * child's own snapshot, two sample terms on a template that has no
     * children yet (so the block can be seen while it is being built), and
     * nothing on an ordinary campaign.
     *
     * @return list<array<string, string>>
     */
    protected function moreEventsVariables(Campaign $campaign): array
    {
        if (array_key_exists('event', $campaign->meta)) {
            return array_values((array) ($campaign->meta['more_events'] ?? []));
        }

        if (! $campaign->isSeries()) {
            return [];
        }

        $start = CarbonImmutable::now()->addDays(14)->setTime(19, 0);

        return [
            self::sampleEvent($start->addDays(9)->setTime(20, 0), 'Neu-Ulm', 'Beispielsaal', '89231'),
            self::sampleEvent($start->addDays(23)->setTime(20, 30), 'Heidenheim', 'Beispielkirche', '89522'),
        ];
    }

    /**
     * One sample term in the shape SeriesSync writes, so a template renders
     * every `{{ event:… }}` field it may use.
     *
     * @return array<string, string>
     */
    protected static function sampleEvent(CarbonImmutable $start, string $city, string $venue, string $postalCode): array
    {
        $weekdays = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];

        return [
            'title' => 'Beispielkonzert',
            'city' => $city,
            'venue' => $venue,
            'street' => 'Beispielstraße 1',
            'postal_code' => $postalCode,
            'country' => 'DE',
            'starts_at' => $start->toIso8601String(),
            'date' => $start->format('d.m.Y'),
            'weekday' => $weekdays[(int) $start->format('N') - 1],
            'date_short' => $start->format('d.m.y'),
            'time' => $start->format('H:i'),
            'time_label' => $start->format('i') === '00' ? $start->format('G').' Uhr' : $start->format('G:i').' Uhr',
            // A sample link, so the ticket button and links are there to be
            // seen while the layout is built. Real terms bring their own.
            'tickets_url' => 'https://example.com/tickets',
            'url' => '',
            'presale_starts_at' => '',
            'presale_date' => '',
        ];
    }

    /**
     * The flat person variables, offered a second time under `subscriber.*`.
     *
     * Which variables a template may use depended on *which node sent it*. An
     * automation's own nodes resolve their config against the run, where the
     * person lives under `subscriber.*`; a `marketing.send_email` body is
     * parsed against this flat array, where no `subscriber` key existed. Antlers
     * resolves an unknown variable to the empty string, so a template written
     * for one context rendered `Hallo ,` in the other — **silently**, with no
     * error anywhere. That is what made it expensive: the mail went out, it just
     * went out wrong. `subscriber` is marketing's own domain word, not an
     * application placeholder, so offering it here is naming the same thing the
     * way the surrounding system already names it.
     *
     * Derived from the array rather than rebuilt beside it, and applied last in
     * both {@see variables()} and {@see archiveVariables()}. The two spellings
     * therefore cannot drift: `archiveVariables()` overrides the flat person
     * keys after the fact, and re-deriving is what keeps `subscriber.first_name`
     * from still holding the recipient's name on a public archive page.
     *
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    protected function withSubscriberAlias(array $variables): array
    {
        $variables['subscriber'] = [
            'email' => $variables['email'],
            'first_name' => $variables['first_name'],
            'last_name' => $variables['last_name'],
            'name' => $variables['name'],
            'unsubscribe_url' => $variables['unsubscribe_url'],
        ];

        return $variables;
    }

    /**
     * The same variables as a send, with the recipient taken out of them.
     *
     * Built on top of {@see variables()} rather than beside it, so a variable
     * added there is available in the archive too. Only the four that describe
     * a person are overridden.
     *
     * `first_name` and `name` become a neutral word instead of an empty string.
     * A greeting is the most common use of either, and an empty value turns
     * `Hallo {{ first_name }},` into `Hallo ,` — visibly broken, on a page
     * indexed by search engines. The word is configurable
     * (`marketing.archive.neutral_name`) because who a reader is addressed as
     * is a matter of voice, and translated by default.
     *
     * `email` stays empty, deliberately. There is no address this copy went to
     * and there is no honest placeholder for one — a made-up address in
     * "this mail was sent to …" is worse than a gap.
     *
     * `unsubscribe_url` and its one-click twin come back from `variables()` as
     * `#` for a call with no subscription. That is the right answer here: there
     * is no subscription to end from a public page, the link is inert rather
     * than broken, and `toText()` already leaves the unsubscribe line out when
     * it sees `#`.
     *
     * @return array<string, mixed>
     */
    public function archiveVariables(
        Campaign $campaign,
        MailingList $list,
        ?string $subjectTemplate = null,
    ): array {
        $neutral = $this->neutralName();

        return $this->withSubscriberAlias(array_merge(
            $this->variables($campaign, $list, null, $subjectTemplate),
            [
                'email' => '',
                'first_name' => $neutral,
                'last_name' => '',
                'name' => $neutral,
            ]
        ));
    }

    /**
     * The four person variables of a preview, as plain text and nothing else.
     *
     * @param  array<string, mixed>  $person
     * @return array{email: string, first_name: string, last_name: string, name: string}
     */
    protected function previewPerson(array $person): array
    {
        $text = fn (string $key): string => is_scalar($person[$key] ?? null) ? trim((string) $person[$key]) : '';

        $first = $text('first_name');
        $last = $text('last_name');
        $email = $text('email');

        return [
            'email' => $email,
            'first_name' => $first,
            'last_name' => $last,
            'name' => $text('name') ?: (trim($first.' '.$last) ?: $email),
        ];
    }

    protected function neutralName(): string
    {
        $configured = config('marketing.archive.neutral_name');

        return is_string($configured) && $configured !== ''
            ? $configured
            : (string) __('marketing::public.archive_neutral_name');
    }

    /**
     * The subject template for this send: variant B's line when this message
     * was assigned to B and the campaign actually defines one, otherwise the
     * campaign subject.
     *
     * The message is the authority on which variant this is. It was decided
     * once, at the audience snapshot, and stored — nothing is re-rolled here.
     * A preview or a test send has no message and therefore always shows A,
     * which is the honest answer: there is no recipient to bucket.
     */
    protected function subjectFor(Campaign $campaign, ?Message $message): string
    {
        if ($message?->variant === VariantAssigner::VARIANT_B && $campaign->hasVariants()) {
            return (string) $campaign->variantSubject;
        }

        return $campaign->subject;
    }

    protected function parse(string $template, array $variables): string
    {
        if ($template === '') {
            return '';
        }

        return (string) Antlers::parse($template, $variables);
    }

    /**
     * The start of every URL that leads this reader to their own self-service
     * pages, as prefixes to compare a rendered `href` against.
     *
     * Why this is asked rather than written down. Until v1.9.0 the renderer
     * matched the literal path `/preferences/`, which was marketing's own
     * preference page. That page is gone — it belongs to `goldnead/statamic-
     * preference-center` now — and the literal has been matching nothing ever
     * since, so every preference link in a campaign was going through the
     * signed redirect and inheriting the 403 this release exists to remove.
     * A second hardcoded path would fail the same way the moment the sibling
     * moves its route. Where a subscriber's links live is decided in exactly
     * one place, {@see PreferenceLink}, so that is who gets asked.
     *
     * The token is cut off the end of each answer on purpose. What comes back
     * is the area, not the one URL: a footer that appends `?utm_source=` to
     * `{{ unsubscribe_url }}` still has to survive, and so does a link to the
     * same page carrying somebody else's token.
     *
     * @return list<string>
     */
    /**
     * The start of every address this installation builds for one subscriber
     * and of the addon's own machine endpoints (open pixel, click redirect,
     * one-click unsubscribe), for a caller that has to recognise them in
     * somebody else's HTML: the public issue pages.
     *
     * Asked of the resolvers rather than written down, for the reason given at
     * {@see selfServiceUrls()}: where those pages live is decided in one place,
     * and `marketing.routes.prefix` is a setting.
     *
     * @return array<int, string>
     */
    public function personalLinkPrefixes(): array
    {
        $prefixes = $this->selfServiceUrls(new Subscription(['token' => 'x-token-x']));

        $machine = trim((string) config('marketing.routes.prefix', '!/marketing'), '/');

        if ($machine !== '') {
            $prefixes[] = rtrim(url('/'), '/').'/'.$machine.'/';
            $prefixes[] = '/'.$machine.'/';
        }

        return array_values(array_unique($prefixes));
    }

    /**
     * Subject and preheader of the public web version: the archive's neutral
     * variables, so a `{{ first_name }}` in a subject becomes the neutral word
     * instead of staying in the page title and the address.
     *
     * @return array{subject: string, preheader: string}
     */
    public function archiveHeadline(Campaign $campaign, MailingList $list): array
    {
        $variables = $this->archiveVariables($campaign, $list, $campaign->subject);

        return [
            'subject' => $this->parse($campaign->subject, $variables),
            'preheader' => $this->parse((string) $campaign->preheader, $variables),
        ];
    }

    protected function selfServiceUrls(?Subscription $subscription): array
    {
        $token = $subscription?->token;

        if (! is_string($token) || $token === '') {
            return [];
        }

        $prefixes = [];

        foreach ([$this->links->manage($token), $this->links->oneClick($token)] as $url) {
            $prefix = strstr($url, $token, true);

            if (is_string($prefix) && $prefix !== '') {
                $prefixes[$prefix] = true;
            }
        }

        return array_keys($prefixes);
    }

    /**
     * Den Serien-Ausstiegs-Link beim Automations-Addon erfragen.
     *
     * Ueber den Container und mit class_exists davor, weil dieses Addon nicht
     * von den Automationen abhaengt — genauso wie AutomationsBridge es
     * andersherum haelt. Ohne das Paket gibt es keine Serien, also auch keinen
     * Link, und eine leere Zeichenkette ist die ehrliche Antwort darauf.
     */
    protected function sequenceUnsubscribeUrl(?string $sequenceUuid, ?Subscription $subscription): string
    {
        $token = $subscription?->token;

        if ($sequenceUuid === null || $sequenceUuid === '' || ! is_string($token) || $token === '') {
            return '';
        }

        $class = 'Goldnead\\StatamicAutomations\\Support\\SequenceOptOutLink';

        if (! class_exists($class)) {
            return '';
        }

        return (string) (app($class)->url($sequenceUuid, $token) ?? '');
    }

    /**
     * Das Netz unter der Vorlage: keine Werbemail ohne Ausweg.
     *
     * `{{ unsubscribe_url }}` steht jeder Vorlage zur Verfuegung, aber eine
     * Vorlage kann es vergessen — und genau das ist passiert: die fuenf
     * Willkommens-Mails von adriangoldner.com gingen monatelang ohne
     * sichtbaren Abmelde-Link raus. Der `List-Unsubscribe`-Kopfeintrag war da,
     * aber den zeigt nicht jedes Mailprogramm, und wer ihn nicht sieht, hat
     * keinen Weg hinaus.
     *
     * Deshalb liegt die Zusicherung hier statt in den Vorlagen: eine Vorlage,
     * die den Link selbst setzt, bleibt unangetastet — erkannt daran, dass die
     * gerenderte Mail bereits auf einen der Selbstbedienungs-Wege zeigt. Nur
     * wenn keiner darin vorkommt, haengt der Renderer einen schlichten Fuss an.
     *
     * Ohne Subscription (Vorschau, Archiv) passiert nichts: dort gibt es keinen
     * Token, und ein Abmelde-Link ohne Token waere eine Attrappe.
     */
    protected function ensureSelfServiceFooter(string $html, array $variables, ?Subscription $subscription): string
    {
        if (! $subscription) {
            return $html;
        }

        foreach ($this->selfServiceUrls($subscription) as $prefix) {
            if (str_contains($html, $prefix)) {
                return $html;
            }
        }

        $unsubscribe = (string) ($variables['unsubscribe_url'] ?? '');

        if ($unsubscribe === '' || $unsubscribe === '#') {
            return $html;
        }

        $footer = $this->selfServiceFooterHtml(
            $unsubscribe,
            (string) ($variables['sequence_unsubscribe_url'] ?? ''),
        );

        // Vor </body>, damit der Fuss innerhalb des Rahmens landet. Eine
        // Vorlage ohne </body> ist ein Fragment — dann ans Ende.
        $pos = strripos($html, '</body>');

        return $pos === false
            ? $html.$footer
            : substr($html, 0, $pos).$footer.substr($html, $pos);
    }

    /**
     * Der angehaengte Fuss. Bewusst mit Inline-Stilen und ohne Klassen:
     * er muss auch dann lesbar sein, wenn die Vorlage gar kein CSS mitbringt.
     */
    protected function selfServiceFooterHtml(string $unsubscribeUrl, string $sequenceUrl = ''): string
    {
        $stil = 'color:#78716C;text-decoration:underline;';

        $links = [];

        /*
         * Der Serien-Ausstieg zuerst.
         *
         * Er ist der kleinere Schritt und fuer die meisten der gemeinte: wer
         * eine Willkommensstrecke nicht zu Ende lesen will, will selten den
         * Newsletter los. Stuende die vollstaendige Abmeldung vorn, klickt sie
         * jemand, weil sie die erste ist — und ist dann ganz weg.
         */
        if ($sequenceUrl !== '') {
            $links[] = sprintf(
                '<a href="%s" style="%s">%s</a>',
                e($sequenceUrl),
                $stil,
                e(__('statamic-automations::sequence.mail_link')),
            );
        }

        $links[] = sprintf(
            '<a href="%s" style="%s">%s</a>',
            e($unsubscribeUrl),
            $stil,
            e(__('marketing::mail.footer_unsubscribe')),
        );

        $zeile = implode(' &nbsp;·&nbsp; ', $links);

        return <<<HTML
        <div style="margin:0;padding:24px 32px;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.55;color:#78716C;text-align:center;">
            {$zeile}
        </div>
        HTML;
    }

    /**
     * Rewrite every absolute http(s) link IN AN ANCHOR to a signed tracking
     * redirect. Self-service links, mailto/tel and every other kind of
     * reference are left untouched.
     *
     * Unsubscribe, confirm and the preference page all carry their token in
     * the path and are the routes a reader has to be able to reach when
     * everything else has failed. Sending them through the signed redirect
     * would hand a sending platform the chance to break them too — a rewritten
     * link plus an appended parameter is a 403, which would leave someone
     * unable to unsubscribe or to change what they receive.
     *
     * `<a …>` and nothing else. Until 2.3.0 this matched any `href` in the
     * document, which in a real layout is not only links: a
     * `<link rel="stylesheet" href="https://fonts.googleapis.com/…">` in the
     * head of Adrian Goldner's newsletter template was rewritten onto the click
     * counter, measured on 13.08.2026. Two consequences, both bad. Every mail
     * client that loads the web font counted a click on a campaign nobody had
     * clicked, so the click rate measured the readers' font settings. And the
     * stylesheet only arrived at all because the redirect happened to work —
     * a signature check that failed, or a provider appending a parameter,
     * would have taken the typography of the mail with it.
     *
     * @param  list<string>  $selfService  prefixes from {@see selfServiceUrls()}
     */
    protected function rewriteLinks(string $html, Message $message, array $selfService = []): string
    {
        return (string) preg_replace_callback(
            '/<a\s([^>]*?)href="(https?:\/\/[^"]+)"/i',
            function (array $matches) use ($message, $selfService) {
                $url = html_entity_decode($matches[2]);

                if ($this->isSelfServiceLink($url, $selfService)) {
                    return $matches[0];
                }

                $tracked = URL::signedRoute('marketing.track.click', [
                    'uuid' => $message->uuid,
                    'url' => $url,
                ]);

                return '<a '.$matches[1].'href="'.e($tracked).'"';
            },
            $html,
        );
    }

    /**
     * Links to a page behind the login become login links for a recipient who
     * has an account.
     *
     * The rewriting is `goldnead/statamic-identity-contracts`' (optional: a
     * `suggest`). Without it, with it switched off, for a recipient without an
     * account or for a user it will not log in, the mail comes back untouched.
     * Only a real send gets here: a preview has no message, and a login link
     * built for nobody in particular would be a credential printed on screen.
     *
     * @return array{0: string, 1: string}
     */
    protected function withAutoLogin(string $html, string $text, ?Subscription $subscription): array
    {
        $class = '\\Goldnead\\IdentityContracts\\AutoLogin\\AutoLogin';

        if ($subscription === null || ! config('marketing.auto_login', true) || ! class_exists($class)) {
            return [$html, $text];
        }

        // A convenience for the reader must never cost the mail: whatever goes
        // wrong in there, the mail goes out with the links it already had.
        try {
            $links = app($class);

            if (! $links->enabled()) {
                return [$html, $text];
            }

            return [$links->rewriteHtml($html, $subscription->email), $links->rewriteText($text, $subscription->email)];
        } catch (\Throwable $e) {
            report($e);

            return [$html, $text];
        }
    }

    /**
     * @param  list<string>  $selfService
     */
    protected function isSelfServiceLink(string $url, array $selfService): bool
    {
        /*
         * Marketing's own two routes, by path. They are checked literally and
         * not only through the resolver because they are the floor: a preview,
         * or a send whose subscription could not be resolved, produces no
         * prefixes at all, and "stopping mail" may not depend on anything
         * having gone right. `/confirm/` is here for the same reason and has
         * no resolver entry of its own — nothing renders it from a variable.
         */
        if (str_contains($url, '/unsubscribe/') || str_contains($url, '/confirm/')) {
            return true;
        }

        // Die Bewertung ist schon signiert und zaehlt selbst. Durch den
        // Klick-Zaehler geleitet waere jede Stimme zugleich ein Klick auf eine
        // Adresse, die niemand je als Link gemeint hat, und die zweite Signatur
        // wuerde die erste nur verpacken.
        if (Route::has('marketing.rate')) {
            $prefix = strstr(route('marketing.rate', ['uuid' => 'U', 'marketingChoice' => Rating::GOOD], true), 'U/'.Rating::GOOD, true);

            if (is_string($prefix) && str_starts_with($url, $prefix)) {
                return true;
            }
        }

        foreach ($selfService as $prefix) {
            if (str_starts_with($url, $prefix)) {
                return true;
            }
        }

        return false;
    }

    protected function appendOpenPixel(string $html, Message $message): string
    {
        $pixel = '<img src="'.e(route('marketing.track.open', ['uuid' => $message->uuid])).'" width="1" height="1" alt="" style="display:none;" />';

        if (stripos($html, '</body>') !== false) {
            return preg_replace('/<\/body>/i', $pixel.'</body>', $html, 1);
        }

        return $html.$pixel;
    }

    /**
     * Plain-text alternative derived from the rendered content.
     *
     * The unsubscribe line is NOT appended here any more. It is written by the
     * text view of {@see CampaignMail}, and moving it
     * there fixed two things at once that could not be fixed here:
     *
     *  - **The language.** This method runs at render time, before the mailable
     *    exists, so `__()` answered in the application locale — English on a
     *    host whose `APP_LOCALE` is `en`, in a German campaign, every time. A
     *    Mailable renders its views inside the recipient's locale, so the same
     *    sentence in the view comes out in the language the brand writes in.
     *  - **The address.** It used the footer link, which resolves to the
     *    preference centre wherever that sibling is installed — a page of
     *    checkboxes on which one click unsubscribes nobody. The text part of a
     *    marketing mail has to carry the link that ends the subscription by
     *    itself, and that is the one-click URL the `List-Unsubscribe` header
     *    already uses.
     */
    /**
     * The text alternative for the whole mail.
     *
     * A campaign has content of its own and the text is made from it. A
     * template send has none (`content` is empty, the template IS the mail),
     * and the text part used to be the unsubscribe line and the postal address
     * alone. The two alternatives then said different things, which is
     * SpamAssassin's MPART_ALT_DIFF. For that case the text comes from the
     * template's own plain text when it has one, else from its rendered HTML.
     *
     * @param  array<string, mixed>  $variables
     */
    protected function textPart(string $content, string $renderedHtml, ?string $templateHandle, array $variables): string
    {
        $text = $this->toText($content);

        if ($text !== '') {
            return $text;
        }

        $plain = $this->findTemplatePlainText($templateHandle);

        if ($plain !== null) {
            return trim($this->parse($plain, $variables));
        }

        $text = $this->toText($this->withoutDocumentNoise($renderedHtml));

        // Template markup is indented and line-broken for humans; keep the
        // paragraphs, drop the runs of blank space between them.
        $text = (string) preg_replace('~[ \t]*\n[ \t]*~', "\n", $text);

        return trim((string) preg_replace('~\n{3,}~', "\n\n", $text));
    }

    /**
     * A whole HTML document reduced to what a reader sees: no head, style or
     * script blocks (`strip_tags()` would keep their text) and no hidden
     * preheader snippet.
     */
    protected function withoutDocumentNoise(string $html): string
    {
        $html = (string) preg_replace('~<(head|style|script|title)\b[^>]*>.*?</\1>~is', '', $html);

        return (string) preg_replace('~<div\b[^>]*display\s*:\s*none[^>]*>.*?</div>~is', '', $html);
    }

    protected function toText(string $contentHtml): string
    {
        $text = $this->keepLinkTargets($contentHtml);
        $text = preg_replace('/<(br|\/p|\/h[1-6]|\/div|\/li)>/i', "\n", $text);

        return trim(html_entity_decode(strip_tags((string) $text)));
    }

    /**
     * Writes each link's target next to its text, before `strip_tags()` eats it.
     *
     * Without this the text part says „Mehr dazu steht auf adriangoldner.com"
     * and goes nowhere: the sentence is a link in the HTML, and in the text
     * there is nothing to follow. Measured on staging on 18.09.2026, where a
     * campaign's whole text part carried exactly one URL, the unsubscribe one.
     *
     * Three links keep their text alone, because the URL would be noise:
     *  - one whose text already IS the URL („https://…" → not twice),
     *  - a `mailto:` whose text already is the address,
     *  - an anchor or an empty target (`#`, ``), which leads nowhere in a text.
     */
    protected function keepLinkTargets(string $html): string
    {
        return (string) preg_replace_callback(
            '~<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)</a>~is',
            function (array $treffer): string {
                $ziel = trim(html_entity_decode($treffer[2]));
                $text = $treffer[3];
                $sichtbar = trim(html_entity_decode(strip_tags($text)));

                if ($ziel === '' || str_starts_with($ziel, '#')) {
                    return $text;
                }

                if ($sichtbar === $ziel || 'mailto:'.$sichtbar === $ziel) {
                    return $text;
                }

                return $text.' ('.$ziel.')';
            },
            $html,
        );
    }
}
