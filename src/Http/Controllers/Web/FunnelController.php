<?php

namespace Goldnead\StatamicFunnels\Http\Controllers\Web;

use Goldnead\BrandContext\Facades\BrandContext;
use Goldnead\StatamicFunnels\Integrations\LeadMagnetsBridge;
use Goldnead\StatamicFunnels\Models\Funnel;
use Goldnead\StatamicFunnels\Models\FunnelStep;
use Goldnead\StatamicFunnels\Models\FunnelVisit;
use Goldnead\StatamicFunnels\Nodes\AccountStep;
use Goldnead\StatamicFunnels\Nodes\CaptureStep;
use Goldnead\StatamicFunnels\Registries\StepRegistry;
use Goldnead\StatamicFunnels\Support\BillingFields;
use Goldnead\StatamicFunnels\Support\BumpRules;
use Goldnead\StatamicFunnels\Support\CheckoutInputs;
use Goldnead\StatamicFunnels\Support\Consent;
use Goldnead\StatamicFunnels\Support\Countdown;
use Goldnead\StatamicFunnels\Support\Embed;
use Goldnead\StatamicFunnels\Support\FunnelMailRenderer;
use Goldnead\StatamicFunnels\Support\FunnelWalk;
use Goldnead\StatamicFunnels\Support\InAppBrowser;
use Goldnead\StatamicFunnels\Support\OrderSummary;
use Goldnead\StatamicFunnels\Support\PaymentsDoor;
use Goldnead\StatamicFunnels\Support\PreviewToken;
use Goldnead\StatamicFunnels\Support\ProbePreview;
use Goldnead\StatamicFunnels\Support\SavedCard;
use Goldnead\StatamicFunnels\Support\Sibling;
use Goldnead\StatamicFunnels\Support\Split;
use Goldnead\StatamicFunnels\Support\SplitResults;
use Goldnead\StatamicFunnels\Support\Tracking;
use Goldnead\StatamicFunnels\Support\TrackingConsent;
use Goldnead\StatamicOffers\Models\Offer;
use Goldnead\StatamicPayments\Support\Catalogue;
use Goldnead\StatamicPayments\Support\Subscriptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Statamic\Contracts\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Http\Responses\DataResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;

/**
 * The front end of a funnel.
 *
 * One route per step, so a visitor can bookmark where they are, a browser back
 * button works, and an email can link into the middle of a flow — which is how
 * the second half of most funnels actually starts.
 */
class FunnelController
{
    /**
     * Was {@see Tracking} fuer die Antwort dieser Anfrage gebaut hat.
     *
     * @var array{head: string, body: string}
     */
    protected array $tracking = ['head' => '', 'body' => ''];

    /** Felder der Kasse, deren Fehler am Feld stehen statt oben in der Liste. */
    protected const FIELD_ERRORS = ['coupon', 'amount'];

    public function __construct(
        protected FunnelWalk $walk,
        protected StepRegistry $registry,
        protected SavedCard $savedCard,
    ) {}

    /** The entry step, under the funnel's own URL. */
    public function entry(Request $request, string $funnel)
    {
        $model = $this->funnel($funnel);
        $step = $model->entryStep();

        // A funnel with no entry cannot be walked. 404 rather than an error
        // page: to a visitor it simply is not there, and a half-built funnel
        // that takes money in the middle is worse than a missing page.
        abort_unless($step !== null, 404);

        if ($request->query->has(Embed::RETURN)) {
            return $this->returned($request, $model);
        }

        return $this->framed($request, $model, $this->render($model, $step));
    }

    public function step(Request $request, string $funnel, string $slug)
    {
        $model = $this->funnel($funnel);
        $step = $model->stepBySlug($slug);

        // A step that only the outside reaches (see Funnel::isOutsideOnly) is not a page anybody opens.
        abort_unless($step !== null && ! $step->disabled && ! $model->isOutsideOnly($step), 404);

        if ($request->query->has(Embed::RETURN)) {
            return $this->returned($request, $model);
        }

        return $this->framed($request, $model, $this->render($model, $step));
    }

    /**
     * Zurueck vom Anbieter nach einem Kauf aus dem Rahmen (F4).
     *
     * Das Einmal-Token wird eingeloest und die Seite ohne es neu geladen, damit
     * es weder im Verlauf noch in einem Tracking-Aufruf steht. Ohne eigenes
     * Cookie bekommt der Browser das des Besuchs; mit einem vorhandenen bleibt
     * es stehen, und die naechste Seite zeigt einmal den zurueckgekehrten Kauf.
     */
    protected function returned(Request $request, Funnel $funnel): SymfonyResponse
    {
        $token = Embed::consumeReturn($funnel, $request);
        $weiter = redirect()->to(Embed::withoutReturn($request->fullUrl()));

        if ($token !== null) {
            if (! $this->walk->hasCookie()) {
                $this->walk->queueCookie($token);
            } elseif ($request->hasSession()) {
                $request->session()->flash(FunnelWalk::RETURNED, $token);
            }
        }

        return Embed::protect($weiter, $funnel, false);
    }

    /**
     * Wer diese Seite rahmen darf (F4), an jeder Antwort.
     *
     * Auch ohne Einbettung: `frame-ancestors 'self'` ist dann die Aussage,
     * dass niemand sonst eine Kasse dieser Site in einen Rahmen legen darf.
     */
    protected function framed(Request $request, Funnel $funnel, mixed $response): SymfonyResponse
    {
        $response = $response instanceof SymfonyResponse ? $response : response($response);

        $tracking = $this->tracking;
        $this->tracking = ['head' => '', 'body' => ''];

        if (($tracking['head'] !== '' || $tracking['body'] !== '')
            && ! $response->isRedirection()
            && str_contains((string) $response->headers->get('Content-Type', 'text/html'), 'html')
            && is_string($content = $response->getContent())) {
            $response->setContent(Tracking::inject($content, $tracking['head'], $tracking['body']));
        }

        // Im Rahmen den signierten Weg aus der Adresse nehmen, bevor irgendein
        // Skript sie liest: ein Pixel schickt die Adresse als `dl=` mit. Der
        // Weg reist ab hier nur in Formularen und Weiterleitungen.
        if (Embed::requested($request)
            && ! $response->isRedirection()
            && str_contains((string) $response->headers->get('Content-Type', 'text/html'), 'html')
            && is_string($content = $response->getContent())) {
            $response->setContent(Embed::withAddressCleanup($content));
        }

        return Embed::protect($response, $funnel, Embed::requested($request));
    }

    /**
     * @param  array<string, mixed>|null  $offer
     * @return array{head: string, body: string}
     */
    protected function trackingFor(Funnel $funnel, FunnelStep $step, FunnelVisit $visit, ?array $offer): array
    {
        try {
            return Tracking::forPage($funnel, $step, $visit, request(), $offer);
        } catch (Throwable $e) {
            Log::warning('statamic-funnels: der Tracking-Code konnte nicht gebaut werden.', [
                'funnel' => $funnel->handle,
                'step' => $step->node_key,
                'error' => $e->getMessage(),
            ]);

            return ['head' => '', 'body' => ''];
        }
    }

    /**
     * A step as the Control Panel sees it.
     *
     * Same rendering as the real thing, and deliberately so: a preview that
     * takes a different path through the code is a preview of the preview. What
     * differs is what it is allowed to touch, which is nothing. No visit is
     * created, no step event is written, no offer impression is counted, and an
     * unpublished funnel renders — because looking at a draft before it goes
     * live is the reason this exists.
     */
    public function preview(Request $request, string $funnel, string $nodeKey)
    {
        // Not `$this->funnel()`: that one insists on `published`, which would
        // make the draft case, the whole point, the one case that 404s.
        $model = Funnel::with(['steps', 'edges'])->where('handle', $funnel)->first();

        abort_unless($model !== null, 404);

        $graph = PreviewToken::graph($request->query('token'), $model);

        abort_unless($graph !== null, 404);

        $step = PreviewToken::step($graph, $nodeKey, $model);

        abort_unless($step !== null, 404);

        return $this->render($model, $step, preview: true);
    }

    protected function funnel(string $handle): Funnel
    {
        $funnel = Funnel::with(['steps', 'edges'])->where('handle', $handle)->first();

        abort_unless($funnel && $funnel->published, 404);

        return $funnel;
    }

    protected function render(Funnel $funnel, FunnelStep $step, bool $preview = false)
    {
        // The dry run's page is a look, whichever door it came through.
        $preview = $preview || ProbePreview::active();

        // In preview nothing about a visitor is real, so nothing about a
        // visitor is written. The template still gets a `visit` shape, because
        // a template that has to test for it would be a template that behaves
        // differently in preview — which defeats the purpose.
        $visit = $preview ? new FunnelVisit(['name' => null, 'email' => null]) : $this->walk->visit($funnel);

        if (! $preview) {
            $this->walk->enter($visit, $step);

            // Ein Gutschein-Link zeigt meist auf den Einstieg, nicht auf die
            // Kasse. Gemerkt wird er deshalb auf jedem Schritt.
            CheckoutInputs::rememberLinkCoupon(request(), $visit);
        }

        // Reaching the end *is* the end. Waiting for a form submit on a page
        // that has no form meant `completed_at` was never set in the ordinary
        // path: `FunnelCompleted` never fired, and "carry on where you left
        // off" sent people back to the thank-you page for ever.
        $weiterNachCode = null;

        if ($step->type === 'finish' && ! $preview) {
            $this->walk->complete($visit, $step);

            if ($redirect = $step->config('redirect')) {
                // Eine 302 fuehrt kein Skript aus. Ist noch ein Kauf-Code
                // offen, kommt erst die Seite und dann die Weiterleitung.
                if (! Tracking::owesPurchaseCode($funnel, $visit, request())) {
                    return redirect()->away((string) $redirect);
                }

                $weiterNachCode = (string) $redirect;
            }
        }

        // A lead magnet step asks lead-magnets for the resource and either
        // waits for the confirmation click or, when access already stands,
        // goes straight on. In a preview nothing is asked: the editor sees the
        // waiting page with an example address.
        $leadMagnet = null;

        if ($step->type === 'lead_magnet') {
            $outcome = $preview
                ? ['status' => LeadMagnetsBridge::STATUS_WAITING, 'email' => 'name@example.com', 'next' => null]
                : app(LeadMagnetsBridge::class)->arrive($funnel, $step, $visit);

            if ($outcome['status'] === LeadMagnetsBridge::STATUS_CONFIRMED) {
                return $outcome['next']
                    ? redirect()->route('statamic-funnels.step', [$funnel->handle, $outcome['next']->slug])
                    : redirect()->route('statamic-funnels.entry', $funnel->handle);
            }

            $leadMagnet = ['status' => $outcome['status'], 'email' => $outcome['email']];
        }

        // The funnel's context, in **one** bag under one key.
        //
        // It used to be spread flat across the view data, and that was a bug
        // with a long fuse: `View::gatherData()` merges `with()` *over* the
        // cascade, so a step handing over `body => null` blanked the `body`
        // field of the very entry it was rendering. It never showed up here
        // because the shipped template has no `body` field of its own and the
        // playground page happened to call its field `sections`. Namespacing is
        // what makes a collision impossible rather than unlikely.
        // Which version this visitor gets, decided once per walk per step. In a
        // preview there is no visitor, so it is always A and nothing is written:
        // an editor clicking through their own funnel must not be counted into
        // their own experiment.
        // Steht bei einem Test mit Automatik ein Gewinner fest? Gefragt hoechstens
        // alle zehn Minuten je Schritt: die Auswertung ist ein paar Abfragen,
        // und die muss nicht jeder Besucher bezahlen. Nie auf Kosten der Seite.
        if (! $preview && Split::running($step) && SplitResults::auto($step)) {
            try {
                if (Cache::add('statamic-funnels:split-decide:'.$funnel->id.':'.$step->node_key, true, 600)) {
                    SplitResults::decide($funnel, $step);
                }
            } catch (Throwable $e) {
                Log::warning('statamic-funnels: der A/B-Test konnte nicht ausgewertet werden.', [
                    'funnel' => $funnel->handle,
                    'step' => $step->node_key,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $step->setRelation('funnel', $funnel);

        // **Die Kasse zeichnet unter der Marke des Angebots**, wie sie spaeter
        // unter ihr bestellt ({@see AdvanceController::offer()}). Sonst steht
        // auf der Seite der Einwilligungstext der Standardmarke, die Kasse
        // vergleicht mit dem der verkaufenden, und jede Bestellung eines
        // Angebots der zweiten Marke endet in „die Bedingungen haben sich
        // geaendert" (gefunden am 23.09.2026 beim Einbetten).
        $this->useOfferBrand($step);

        $variant = Split::variantFor($step, $preview ? null : $visit);

        $embedded = ! $preview && Embed::requested(request());

        $context = [
            'handle' => $funnel->handle,
            'title' => $funnel->title,
            // Null when the site has switched the shipped styling off, which is
            // what somebody with their own design does.
            'styles' => config('statamic-funnels.styles', true)
                ? asset('vendor/statamic-funnels/funnels.css')
                : null,
            // The ticking script, and only where a step actually has a clock.
            // Same switch as the stylesheet: a site with its own front end
            // turns both off and loses nothing but the drawing.
            'scripts' => config('statamic-funnels.styles', true)
                ? asset('vendor/statamic-funnels/funnels.js')
                : null,
            // Die Sprache der Seite, fuer `<html lang>`.
            'locale' => str_replace('_', '-', (string) app()->getLocale()),
            // Ob statamic-consent da ist: dann bindet die mitgelieferte
            // Vorlage dessen Skript und Banner ein, und geparkter
            // Tracking-Code startet nach der Einwilligung.
            //
            // Nicht `consent`: der Schluessel stuende in der Vorlage flach neben
            // dem Tag `{{ consent:head }}` und verdeckte ihn.
            'consent_addon' => TrackingConsent::addonPresent(),
            // Das Banner nicht im Rahmen: dort deckte es das Angebot ab. Was
            // geparkt ist, bleibt im Rahmen geparkt; der Kauf-Code laeuft
            // oben auf der Danke-Seite.
            'consent_banner' => TrackingConsent::addonPresent() && ($preview || ! Embed::requested(request())),
            'step' => [
                'key' => $step->node_key,
                'type' => $step->type,
                'label' => $step->label,
                'slug' => $step->slug,
            ],
            'headline' => $step->config('headline'),
            'body' => $step->config('body'),
            // What the template posts back to. Built here so no template has to
            // know how this addon routes.
            //
            // Im Rahmen einer fremden Seite (F4) die eingebettete Route, mit
            // dem signierten Weg in der Adresse: so funktioniert auch eine
            // eigene Vorlage, die nur `funnel:action` kennt.
            'action' => $embedded
                ? route('statamic-funnels.advance-embed', [$funnel->handle, $step->node_key]).'?'.http_build_query([Embed::WALK_INPUT => Embed::walkLink((string) $visit->token)])
                : route('statamic-funnels.advance', [$funnel->handle, $step->node_key]),
            // Null ausserhalb eines Rahmens.
            'embed' => $embedded ? ['walk' => Embed::walkLink((string) $visit->token)] : null,
            'form' => $step->config('form'),
            'offer' => $this->offerFor($step, $preview, $preview ? null : $visit),
            // Ob dieser Schritt ohne erneute Karteneingabe abbuchen wuerde, und
            // womit. Null heisst: normale Kasse, der Kaeufer geht zum Anbieter.
            //
            // Die Seite muss es sagen, bevor sie es tut. Eine Abbuchung, die
            // erst im Kontoauszug auftaucht, ist keine Bequemlichkeit mehr —
            // und § 312j Abs. 3 BGB verlangt die wesentlichen Angaben
            // unmittelbar ueber dem Knopf, die Zahlungsart eingeschlossen.
            // In der Vorschau gibt es keinen Besucher und damit nichts zu
            // sagen.
            'saved_card' => $step->type === 'offer'
                ? $this->savedCard->forTemplate($preview ? null : $visit)
                : null,
            // Die Belehrung und der Wortlaut am Haken, mit Fassung. Was hier
            // steht, schickt die Seite als `consent_text` zurueck, und der
            // Server nimmt nur an, was mit dem geltenden Text uebereinstimmt.
            'withdrawal' => $this->withdrawalFor($step, $preview ? null : $visit),
            // Null when this step has no deadline. A template that has to test
            // for it is a template that behaves the same either way.
            'countdown' => Countdown::forTemplate($step, $preview ? null : $visit),
            'visit' => ['email' => $visit->email, 'name' => $visit->name],
            // Wonach der Capture-Schritt fragt, und was davon schon dasteht.
            // Getrennt von `visit`, weil `visit` sagt, wer da ist, und dies
            // hier, was die Rechnung von ihm braucht.
            'billing' => $step->type === 'capture'
                ? self::billingForTemplate($funnel, $step, $preview ? null : $visit)
                : null,
            // Der Newsletter-Haken unter dem E-Mail-Feld. Null, wenn der
            // Schritt ihn verbirgt. Nie vorangekreuzt — ausser der Besuch hat
            // ihn schon einmal selbst gesetzt und laedt die Seite neu.
            'newsletter' => $step->type === 'capture'
                ? self::newsletterForTemplate($step, $preview ? null : $visit)
                : null,
            // Der Lead-Magnet-Schritt: `waiting` (Mail unterwegs), `no_email`,
            // `unavailable` oder `failed`. Null auf jedem anderen Schritt.
            'lead_magnet' => $leadMagnet,
            // Der Konto-Schritt: ob „Spaeter" erlaubt ist.
            'account' => $step->type === 'account'
                ? [
                    'optional' => AccountStep::isOptional((array) ($step->config ?? [])),
                    // Wohin, wenn es das Konto schon gibt: die Seite der Site
                    // fuer „Passwort vergessen", sonst die des Control Panels.
                    'reset_url' => self::passwordResetUrl(),
                ]
                : null,
            // Was in diesem Lauf gekauft wurde. Null, solange nichts bezahlt
            // ist — eine Danke-Seite, die „Danke" sagt und den Kauf nicht
            // kennt, ist der Zustand, den das hier beendet.
            'order' => OrderSummary::forVisit($preview ? null : $visit),
            // Templates can say so. Statamic's own preview sets `live_preview`;
            // this is the same idea under this addon's own name.
            'preview' => $preview,
            // So a template can style or measure the two apart if it wants to.
            'variant' => $variant,
            // Das Captcha von statamic-payments (P7), als fertiges Markup. Ist
            // es eingeschaltet und fehlt auf der Seite, lehnt payments jede
            // Kasse ab. Leer, wenn es aus ist oder payments es nicht kennt.
            'captcha' => $step->type === 'offer' ? PaymentsDoor::captcha() : '',
            // Der Haken fuer Erinnerungen bei Abbruch (payments P8). Null,
            // wenn payments keine verschickt oder keine Einwilligung will.
            'reminder' => $step->type === 'offer' && PaymentsDoor::asksForReminder()
                ? ['label' => PaymentsDoor::reminderLabel()]
                : null,
            // Der Hinweis im Browser von Instagram, Facebook, TikTok und
            // LinkedIn (F3). Null ueberall sonst.
            'in_app_browser' => InAppBrowser::forTemplate($funnel, request(), $preview),
        ];

        // B's overrides, where B has any. Applied to the bag rather than to the
        // step, so nothing about the saved graph changes when somebody looks.
        $context = Split::apply($step, $variant, $context);

        // Das Skript, nur wo es etwas zu zeichnen gibt.
        $context['script'] = self::needsScript($context) ? $context['scripts'] : null;

        // Tracking-Code und Meta-Pixel (F6, F7), fuer die fertige Antwort.
        // Nie in der Vorschau: ein Redakteur, der seine Seite ansieht, ist
        // kein Besucher, auch nicht fuer eine Werbeplattform.
        $this->tracking = $preview
            ? ['head' => '', 'body' => '']
            : $this->trackingFor($funnel, $step, $visit, $context['offer'] ?? null);

        if ($weiterNachCode !== null) {
            // Zwei Sekunden, damit Zaehlpixel laden koennen.
            $this->tracking['head'] .= "\n".'<meta http-equiv="refresh" content="2;url='.e($weiterNachCode).'">';
        }

        // A step can point at a Statamic entry, and then *that* is the page:
        // its own template, its own content, its own page builder. The funnel
        // adds its context on top and otherwise stays out of the way.
        //
        // This is the whole answer to "where is the landing page builder". There
        // isn't one and there should not be one: Statamic has Bard, Replicator
        // and whatever sets the site has defined, and a second, worse builder
        // inside an addon would be the wrong thing to maintain.
        //
        // Delivered through Statamic's own `DataResponse` rather than by
        // building the view by hand. Hand-building looked equivalent and was
        // not: it skipped `protect()`, `handlePrivateEntries()` and the entry's
        // `redirect` field, so a password-protected or date-gated page went out
        // in the clear the moment a funnel step pointed at it.
        // Beim Weiterleiten nach dem Kauf-Code nur die mitgelieferte Seite: ein
        // Eintrag oder eine eigene Vorlage neben `redirect` wurde nie gezeigt
        // und darf jetzt nicht in ein 404 oder eine Anmeldung fuehren.
        if ($weiterNachCode === null && $entry = $this->entryFor($step, $context['entry'] ?? null)) {
            return (new DataResponse($entry))
                ->with(['funnel' => $context])
                ->toResponse(request());
        }

        $template = $weiterNachCode === null ? $this->templateFor($step, $context['template'] ?? null) : null;

        // A named template if the site has one, and a shipped fallback if not.
        // The fallback matters more than it looks: a funnel that renders nothing
        // until somebody writes four templates never gets tried out.
        $view = $template !== null && view()->exists($template) ? $template : 'statamic-funnels::step';

        // The shipped view keeps the flat keys as well, because it is this
        // addon's own template and there is nothing here to collide with. A
        // site writing its own template should read `funnel:` — that is the
        // documented shape, and the only one that is safe on an entry.
        //
        // `csrf_field` has to be handed over explicitly. A plain Laravel
        // `view()` does not run Statamic's cascade, which is where that
        // variable normally comes from — so the four `{{ csrf_field }}` in the
        // shipped template rendered to nothing, every form posted without a
        // token, and **every step of every funnel answered 419 Page Expired**.
        // The addon's own core function was not walkable, and it looked like a
        // session problem rather than a missing variable.
        return view($view, [
            'funnel' => $context,
            'csrf_field' => csrf_field(),
            'csrf_token' => csrf_token(),
            // **Warum der letzte Versuch nichts gekauft hat.**
            //
            // Aus demselben Grund wie `csrf_field` daneben ausdruecklich
            // uebergeben: ein von Hand gebautes `view()` laeuft nicht durch
            // Statamics Kaskade, und Laravels `$errors` ist ein
            // `ViewErrorBag`, ueber den Antlers nicht laufen kann. Ohne diese
            // Zeile landete jede Verweigerung der Kasse auf einer Seite, die
            // schweigt — abgelaufener Countdown, Angebot nicht verkaeuflich,
            // veralteter Einwilligungstext, fehlende oder unbekannte
            // Zahlweise. Der Kaeufer drueckt „Bestellen", kommt zurueck und
            // sieht keinen Grund; von einem kaputten Knopf ist das von aussen
            // nicht zu unterscheiden.
            //
            // Als flache Liste von Saetzen, weil eine Vorlage sie so ausgeben
            // kann, ohne die Feldnamen des Formulars zu kennen.
            //
            // Im Rahmen kommt die Sitzung nicht an; dort reisen die Fehler
            // signiert in der Adresse ({@see Embed::errorsFrom()}).
            //
            // Ohne die Fehler, die an ihrem Feld stehen (`field_errors`).
            'errors' => array_values(array_unique(array_merge(
                collect(session('errors')?->getBag('default')?->messages() ?? [])
                    ->except(self::FIELD_ERRORS)->flatten()->all(),
                Embed::errorsFrom(request()),
            ))),
            // Die Meldung am Feld, fuer Code und Betrag der Kasse.
            'field_errors' => collect(self::FIELD_ERRORS)
                ->mapWithKeys(fn (string $feld) => [$feld => session('errors')?->getBag('default')?->first($feld) ?: null])
                ->all(),
        ] + $context);
    }

    /**
     * Die Marke des Angebots dieses Schritts zur aktuellen machen, wenn es eine hat.
     *
     * Still, wenn es nicht geht: eine geloeschte Marke laesst die Kasse beim
     * Bestellen ablehnen und ins Log schreiben; die Seite selbst soll trotzdem
     * aufgehen.
     */
    protected function useOfferBrand(FunnelStep $step): void
    {
        if ($step->type !== 'offer' || ! BrandContext::multiBrandEnabled()) {
            return;
        }

        $handle = $step->config('offer');
        $offer = is_string($handle) && $handle !== '' ? Offer::query()->where('handle', $handle)->first() : null;

        if (! $offer || (int) $offer->brand_id <= 0) {
            return;
        }

        try {
            BrandContext::setCurrent((int) $offer->brand_id);
        } catch (Throwable) {
            // Siehe oben.
        }
    }

    /**
     * Ob die Seite `funnels.js` braucht.
     *
     * Eine Uhr, die tickt, Bumps mit Regeln, der Hinweis im In-App-Browser,
     * eine eingebettete Seite. Eine gewoehnliche Seite laedt kein Skript.
     *
     * @param  array<string, mixed>  $context
     */
    protected static function needsScript(array $context): bool
    {
        if (! $context['scripts']) {
            return false;
        }

        $bumpsMitRegeln = collect($context['offer']['bumps'] ?? [])
            ->contains(fn (array $bump) => $bump['options'] !== '' || $bump['requires'] !== null);

        return $context['countdown'] !== null
            || $bumpsMitRegeln
            || ! empty($context['offer']['pricing_options'])
            || ! empty($context['in_app_browser'])
            || ! empty($context['embed']);
    }

    /**
     * `subscription` when the only way to pay is an open-ended subscription,
     * otherwise `order`. A mix of one-off and recurring options keeps the
     * general wording: the radio changes without a reload, the button does not.
     */
    protected function orderKind(Offer $offer): string
    {
        $options = $offer->pricingOptions();

        if ($options !== []) {
            $all = collect($options)->every(fn (array $option) => $option['type'] === Offer::PRICING_SUBSCRIPTION);

            return $all ? 'subscription' : 'order';
        }

        return $offer->isRecurring() && ! ($offer->times > 0) ? 'subscription' : 'order';
    }

    /**
     * The template a step names, if it is allowed to name it.
     *
     * A step's `template` is typed in the Control Panel by somebody with the
     * funnels permission, and it used to go straight into `view()`. Together
     * with the preview that was a way to render **any** view in the application
     * with data of one's choosing, without saving anything and without leaving a
     * trace. A namespace is refused outright and the name has to look like a
     * template name.
     */
    protected function templateFor(FunnelStep $step, mixed $named = null): ?string
    {
        $template = trim((string) ($named ?? $step->config('template')));

        if ($template === '' || str_contains($template, '::')) {
            return null;
        }

        if (! preg_match('/^[A-Za-z0-9._\/-]+$/', $template) || str_contains($template, '..')) {
            return null;
        }

        $prefix = trim((string) config('statamic-funnels.template_prefix', ''), '/');

        return $prefix === '' ? $template : $prefix.'/'.$template;
    }

    /**
     * The entry a step points at, if it points at one that is fit to show.
     *
     * An unpublished entry is treated as no entry rather than as an error: a
     * page pulled back into draft should make the funnel fall back to its own
     * rendering, not break the walk for everybody mid-purchase.
     */
    protected function entryFor(FunnelStep $step, mixed $id = null): ?Entry
    {
        $id ??= $step->config('entry');

        if (! is_string($id) || $id === '') {
            return null;
        }

        $entry = EntryFacade::find($id);

        if (! $entry) {
            return null;
        }

        // The localisation for the site being served. Without this a
        // multi-site install shows one language's page under every site's URL,
        // and the entry's own template lookup misses site-specific views.
        $entry = $entry->in(Site::current()->handle()) ?? $entry;

        // Draft is the one case handled here rather than by `DataResponse`.
        // `handleDraft()` would 404, and a page pulled back into draft must not
        // take the funnel down with it: the step falls back to its own
        // rendering and the walk carries on. Everything else — password
        // protection, `private`, the entry's `redirect` — is Statamic's job and
        // is deliberately left to it.
        if (! $entry->published()) {
            return null;
        }

        return $entry;
    }

    /**
     * Was der Capture-Schritt an Rechnungsangaben will, und was schon dasteht.
     *
     * `address` ist der Schalter fuer die vier Felder, `name_required` der fuer
     * das Sternchen am Namen. Die Werte daneben kommen aus dem Besuch, damit
     * jemand, der zurueckgeht oder neu laedt, nicht alles noch einmal tippt —
     * und damit ein zweiter Schritt im selben Lauf zeigt, was der erste schon
     * erhoben hat.
     *
     * In der Vorschau gibt es keinen Besucher: dann stehen die Felder leer da,
     * was genau das ist, was ein neuer Besucher sieht.
     *
     * @return array<string, mixed>
     */
    protected static function billingForTemplate(Funnel $funnel, FunnelStep $step, ?FunnelVisit $visit): array
    {
        $mode = (string) ($step->config('billing') ?: CaptureStep::BILLING_MINIMAL);

        if (! in_array($mode, CaptureStep::billingModes(), true)) {
            $mode = CaptureStep::BILLING_MINIMAL;
        }

        // Die Felder aus der Bibliothek, wenn das Angebot sie bestimmt. Null
        // heisst: Bibliothek nicht erreichbar, dann wie `minimal`.
        $fields = BillingFields::forStep($funnel, $step);

        if ($mode === CaptureStep::BILLING_OFFER && $fields === null) {
            $mode = CaptureStep::BILLING_MINIMAL;
        }

        // `??` faengt den fehlenden Besuch der Vorschau schon ab; ein `?->`
        // davor waere doppelt gemoppelt und faellt der statischen Analyse auf.
        $bekannt = (array) (($visit->meta ?? [])['billing'] ?? []);

        return [
            'mode' => $mode,
            'address' => $mode === CaptureStep::BILLING_FULL,
            'name_required' => $mode === CaptureStep::BILLING_NAME || $mode === CaptureStep::BILLING_FULL,
            'street' => $bekannt['street'] ?? null,
            'postal_code' => $bekannt['postal_code'] ?? null,
            'city' => $bekannt['city'] ?? null,
            'country' => $bekannt['country'] ?? null,
            // Modus `offer`: die Felder mit dem, was schon dasteht. Das
            // Namensfeld der Vorlage bleibt, wenn die Bibliothek `name` fuehrt,
            // sonst ist es freiwillig wie bei `minimal`.
            'fields' => $mode === CaptureStep::BILLING_OFFER
                ? array_map(function (array $field) use ($bekannt) {
                    $value = $bekannt[$field['key']] ?? null;

                    // Optionen als Liste mit `selected`, weil Antlers in der
                    // Schleife den aeusseren Wert nicht mehr sieht.
                    $options = [];

                    foreach ($field['options'] as $optionValue => $label) {
                        $options[] = ['value' => (string) $optionValue, 'label' => $label, 'selected' => (string) $optionValue === (string) $value];
                    }

                    return ['options' => $options, 'value' => $value] + $field;
                }, array_values(array_filter($fields, fn (array $field) => $field['key'] !== 'name')))
                : [],
            'name_from_library' => $mode === CaptureStep::BILLING_OFFER
                ? collect($fields)->firstWhere('key', 'name')
                : null,
        ];
    }

    /**
     * Die gerenderte Mail eines Mail-Knotens, mit Beispieldaten.
     *
     * Derselbe Pass wie die Seiten-Vorschau, dieselbe Bindung an einen Funnel,
     * derselbe Graph — auch ein Mail-Knoten, der noch nie gespeichert wurde.
     * Ohne Vorlage kommt kein Fehler, sondern ein Platzhalter, der es sagt:
     * das ist der Zustand, in dem jemand den Knoten gerade angelegt hat.
     */
    public function previewMail(Request $request, string $funnel, string $nodeKey)
    {
        $model = Funnel::with(['steps', 'edges'])->where('handle', $funnel)->first();

        abort_unless($model !== null, 404);

        $graph = PreviewToken::graph($request->query('token'), $model);

        abort_unless($graph !== null, 404);

        $step = PreviewToken::step($graph, $nodeKey, $model);

        abort_unless($step !== null && $step->type === 'mail', 404);

        // Ein Besuch, den es nicht gibt: Beispielname, Beispieladresse, nichts
        // geschrieben. Und eine Bestellung ueber das Angebot des Funnels, damit
        // `order.*` in der Vorschau etwas zeigt.
        $visit = new FunnelVisit([
            'name' => 'Maria Beispiel',
            'email' => 'maria.beispiel@example.com',
            'current_node_key' => $model->entryStep()?->node_key,
        ]);
        $visit->setRelation('funnel', $model);

        $offer = $this->firstOfferIn($graph);

        $sample = OrderSummary::sample(
            $offer?->name,
            $offer?->amountCent(),
            $offer?->currency() ?? 'EUR',
            $visit->email,
        );

        try {
            $mail = app(FunnelMailRenderer::class)->render($step, $visit, $sample);
        } catch (Throwable $e) {
            return response($this->placeholder($e->getMessage()))
                ->header('Content-Type', 'text/html; charset=utf-8');
        }

        return response($mail['html'])->header('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * Das erste Angebot im vorgeschauten Graphen, fuer die Beispielbestellung.
     *
     * @param  array<string, mixed>  $graph
     */
    protected function firstOfferIn(array $graph): ?Offer
    {
        foreach ($graph['nodes'] ?? [] as $node) {
            if (($node['type'] ?? null) !== 'offer') {
                continue;
            }

            $handle = $node['config']['offer'] ?? null;

            if (! is_string($handle) || $handle === '') {
                continue;
            }

            $offer = Offer::query()->where('handle', $handle)->first();

            if ($offer) {
                return $offer;
            }
        }

        return null;
    }

    /** Was das Vorschaufenster zeigt, wenn es keine Mail zu zeigen gibt. */
    protected function placeholder(string $reason): string
    {
        $title = e(__('statamic-funnels::messages.mail_preview_empty'));
        $reason = e($reason);

        return <<<HTML
        <!doctype html>
        <html lang="de">
        <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>{$title}</title>
            <style>
                body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #f3f4f6; color: #6b7280; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; text-align: center; padding: 24px; }
                p { margin: 0; font-size: 14px; line-height: 1.5; max-width: 32rem; }
                strong { display: block; color: #111827; font-weight: 600; margin-bottom: 4px; }
            </style>
        </head>
        <body>
            <p><strong>{$title}</strong>{$reason}</p>
        </body>
        </html>
        HTML;
    }

    protected static function passwordResetUrl(): ?string
    {
        $configured = trim((string) config('statamic-funnels.password_reset_url', ''));

        if ($configured !== '') {
            return $configured;
        }

        return Route::has('statamic.cp.password.request') ? route('statamic.cp.password.request') : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected static function newsletterForTemplate(FunnelStep $step, ?FunnelVisit $visit): ?array
    {
        $mode = (string) ($step->config('newsletter') ?: CaptureStep::NEWSLETTER_OPTIONAL);

        if ($mode === CaptureStep::NEWSLETTER_HIDDEN) {
            return null;
        }

        $bisher = (array) ((($visit->meta ?? [])['newsletter']) ?? []);

        return [
            'label' => AdvanceController::newsletterLabel($step),
            'checked' => (bool) ($bisher['opted_in'] ?? false),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function withdrawalFor(FunnelStep $step, ?FunnelVisit $visit): ?array
    {
        if ($step->type !== 'offer') {
            return null;
        }

        $handle = $step->config('offer');

        if (! is_string($handle) || $handle === '') {
            return null;
        }

        $offer = Offer::query()->where('handle', $handle)->first();

        return $offer ? Consent::forTemplate($offer, $visit) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function offerFor(FunnelStep $step, bool $preview = false, ?FunnelVisit $visit = null): ?array
    {
        $handle = $step->config('offer');

        if (! is_string($handle) || $handle === '') {
            return null;
        }

        $offer = Offer::query()->where('handle', $handle)->first();

        if (! $offer || ! $offer->isSellable()) {
            return null;
        }

        // Counted only when somebody real saw it. An editor clicking through
        // their own funnel twenty times while building it would otherwise drive
        // the acceptance rate to nothing, and that number is the one thing the
        // offers screen is for.
        if (! $preview) {
            $offer->recordShown();
        }

        $prefix = (string) config('statamic-offers.handle_prefix', 'offer:');

        // Die gewaehlte Zahlweise: nach einer Ablehnung die zuletzt gewaehlte.
        $optionen = $offer->pricingOptions();
        $keys = array_column($optionen, 'key');
        $alt = old('pricing_option');
        $gewaehlt = is_string($alt) && in_array($alt, $keys, true) ? $alt : ($keys[0] ?? null);
        $gewaehlteOption = collect($optionen)->firstWhere('key', $gewaehlt);
        $gewaehltePreis = $gewaehlteOption ? Offer::localise($gewaehlteOption['amount_cent']).' '.$offer->currency() : null;

        $bumps = $this->bumpsFor($step, $offer, $visit);
        $code = config('statamic-funnels.coupons', true)
            ? (is_string(old('coupon')) ? old('coupon') : CheckoutInputs::prefilledCoupon(request(), $visit, $offer))
            : null;
        $faellig = $this->firstPaymentFor($offer, $bumps, $code, $keys, $gewaehlt);

        return [
            'handle' => $offer->handle,
            'buy_handle' => $prefix.$offer->handle,
            'name' => $offer->name,
            'headline' => $offer->headline ?: $offer->name,
            'body' => $offer->body,
            // Two shapes on purpose: `amount` keeps the dot for anything that
            // parses, `amount_local` is what a person reads. A German page
            // showing "249.00" is a machine talking.
            'amount' => $offer->amount(),
            'amount_local' => $offer->amountLocal(),
            'compare_at' => $offer->compareAt(),
            'compare_at_local' => $offer->compareAtLocal(),
            'currency' => $offer->currency(),
            'button_label' => $offer->button_label,
            // Which translated order button the page shows. The offer's own
            // `button_label` is advertising copy and never reaches a button
            // that triggers a payment (§ 312j Abs. 3 BGB). `subscription`
            // only when every way to pay is an open-ended subscription, so the
            // wording is never wrong whichever radio is ticked.
            'order_kind' => $this->orderKind($offer),
            // The tick-boxes beside the order button. Named by the offer, not
            // by the page, so a template cannot add one — and a bump that has
            // been switched off simply stops appearing.
            //
            // Mit den Regeln des Kassenschritts (F1): wer den Bump nicht sehen
            // soll, bekommt ihn gar nicht erst; Zahlweise und Abhaengigkeit
            // reisen als Angaben fuer das Skript mit, das ein- und ausblendet.
            'bumps' => $bumps,
            // Whether the page should show a field for a code at all.
            'coupons' => (bool) config('statamic-funnels.coupons', true),
            // Was im Code-Feld steht: der Code aus dem Gutschein-Link, oder
            // einer, der seit einem frueheren Kauf fuer den ganzen Lauf gilt.
            // Vorbelegt, nicht eingeloest — das macht erst der Korb.
            // Nach einem Fehler steht das Getippte wieder da.
            'coupon_code' => $code,
            // **„Heute faellig": was die erste Zahlung bucht**, nicht der
            // Angebotspreis. Ein Abo mit bezahltem Testmonat bucht den
            // Testbetrag, ein Gutschein mindert die Zahlung; wer den
            // Angebotspreis als „Gesamt heute" zeigt, nennt eine Zahl, die
            // nicht abgebucht wird (Staging-Testkauf 09.10.2026: 65 statt 45,
            // 37 statt 27 EUR; § 312j BGB). Die Zahl kommt aus
            // `Basket::firstPaymentCent()`, derselben Rechnung wie die Kasse.
            //
            // Null, wenn das installierte offers sie nicht kennt oder der
            // Betrag erst gewaehlt wird („Zahl, was du willst"): dann steht
            // nichts da, statt einer erfundenen Zahl.
            'first_payment_cent' => $faellig['cent'] ?? null,
            'first_payment' => isset($faellig['cent']) ? number_format($faellig['cent'] / 100, 2, '.', '') : null,
            'first_payment_local' => isset($faellig['cent']) ? Offer::localise($faellig['cent']) : null,
            // Fuer das Skript: je Zahlweise und je Auswahl an Bumps die Zahl,
            // als JSON. Das Skript rechnet nicht, es schlaegt nach.
            'first_payment_table' => isset($faellig['table']) ? json_encode($faellig['table'], JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT) : null,
            // Weicht die erste Zahlung vom Preis ab? Dann braucht die Kasse
            // die Zeile; sonst bleibt die Seite, wie sie war.
            'first_payment_differs' => (bool) ($faellig['differs'] ?? false),
            // „Zahl, was du willst": Grenzen und Vorschlag fuer das Betragsfeld.
            // Null bei einem festen Preis.
            'pwyw' => CheckoutInputs::payWhatYouWant($offer),
            // Die Laenderfrage, wenn das Angebot eine Regel hat und das Land
            // noch nicht aus der Anmeldung bekannt ist.
            'country' => CheckoutInputs::countryQuestion($offer, $visit),
            // **Der Zahlungsrhythmus, wenn das Angebot einen fuehrt.**
            //
            // Nicht Schmuck, sondern Pflichtangabe: § 312j Abs. 2 BGB will den
            // Gesamtpreis und die Laufzeit unmittelbar ueber dem Bestellknopf.
            // Ohne diesen Schluessel kann eine Vorlage nur raten, und die
            // Vorlage auf adriangoldner.com riet falsch — sie schrieb
            // „Einmalig · kein Abo" ueber einen Vertrag ueber drei Raten.
            'plan' => $this->planFor($prefix.$offer->handle, $offer->currency()),
            // **Die Zahlweisen zur Auswahl.** Leer heisst „ein Preis", und
            // dann bleibt die Seite genau die, die sie vorher war.
            //
            // Je Option derselbe Satz Angaben wie fuer das Angebot selbst,
            // ueber denselben Weg geholt: `plan` kommt aus dem Katalog, nicht
            // aus der Angebotszeile. Eine Seite, die einen anderen Rhythmus
            // nennt als den, der abgebucht wird, ist der Fehler, gegen den
            // diese Angabe geschrieben ist — und bei drei Optionen
            // nebeneinander gibt es drei Gelegenheiten dafuer.
            'pricing_options' => array_map(fn (array $option) => [
                'key' => $option['key'],
                // Der Schluessel, wenn niemand eine Bezeichnung eingetragen
                // hat. Der Rueckfall steht hier und nicht im Modell: dort
                // gelesen wuerde er beim naechsten Speichern im CP als
                // Bezeichnung in der Spalte landen, ohne dass jemand ihn
                // getippt hat. Haesslich in der Kasse ist besser als eine
                // erfundene Bezeichnung in der Datenbank.
                'label' => $option['label'] !== '' ? $option['label'] : $option['key'],
                'type' => $option['type'],
                // Zwei Formen, wie beim Angebot darueber: `amount` behaelt den
                // Punkt fuer alles, was parst, `amount_local` ist das, was ein
                // Mensch liest.
                'amount' => number_format($option['amount_cent'] / 100, 2, '.', ''),
                'amount_local' => Offer::localise($option['amount_cent']),
                'currency' => $offer->currency(),
                'plan' => $this->planFor($prefix.$offer->handle.':'.$option['key'], $offer->currency()),
                // Was diese Zahlweise heute bucht (ohne Bumps), aus derselben Tabelle.
                'first_payment_local' => isset($faellig['table'][$option['key']][''])
                    ? Offer::localise($faellig['table'][$option['key']][''])
                    : null,
                // Vorausgewaehlt: nach einer Ablehnung die zuletzt gewaehlte,
                // sonst die erste.
                'checked' => $option['key'] === $gewaehlt,
            ], $offer->pricingOptions()),
            // Der Preis oben: der der gewaehlten Zahlweise, sonst der des Angebots.
            'price_local' => $gewaehltePreis ?? trim(($offer->amountLocal() ?? '').' '.$offer->currency()),
        ];
    }

    /**
     * Was die erste Zahlung bucht, fuer jede Auswahl, die die Kasse zulaesst.
     *
     * Gefragt wird der **Korb**, derselbe, den die Kasse beim Bestellen baut
     * (`Basket::firstPaymentCent()`): Testmonat, Gutschein, Einrichtungsgebuehr
     * und Bumps sind dort gerechnet, nicht hier ein zweites Mal. Hier wird nur
     * jede Auswahl einmal durchgefragt, damit das Skript nachschlagen kann statt
     * zu rechnen.
     *
     * Die Tabelle: Zahlweise (`''` bei einem Angebot ohne Zahlweisen) → die
     * angekreuzten Bumps, sortiert und mit Komma verbunden (`''` fuer keinen)
     * → Cent. Mehr als sechs Bumps ergeben keine Tabelle (64 Faelle und mehr
     * sind keine Kasse mehr); dann zeigt die Seite keine Zeile statt einer
     * halben.
     *
     * @param  list<array<string, mixed>>  $bumps  die Bumps, wie `bumpsFor()` sie liefert
     * @param  list<string>  $optionKeys
     * @return array{cent: int, table: array<string, array<string, int>>, differs: bool}|null
     */
    protected function firstPaymentFor(Offer $offer, array $bumps, ?string $code, array $optionKeys, ?string $gewaehlt): ?array
    {
        if (CheckoutInputs::isPayWhatYouWant($offer)) {
            return null;
        }

        $handles = array_values(array_unique(array_column($bumps, 'handle')));

        if (count($handles) > 6) {
            return null;
        }

        // Alle Teilmengen der Bumps, als sortierte Listen.
        $mengen = [[]];

        foreach ($handles as $handle) {
            foreach ($mengen as $menge) {
                $mengen[] = array_merge($menge, [$handle]);
            }
        }

        $zahlweisen = $optionKeys === [] ? [''] : $optionKeys;
        $tabelle = [];
        $differs = false;

        try {
            foreach ($zahlweisen as $zahlweise) {
                foreach ($mengen as $menge) {
                    sort($menge);
                    $korb = CheckoutInputs::basket($offer, $menge, $code, $zahlweise === '' ? null : $zahlweise, null, null);
                    $cent = Sibling::call($korb, 'firstPaymentCent');

                    if (! is_int($cent)) {
                        // Ein offers ohne `firstPaymentCent()`: keine halbe Tabelle.
                        return null;
                    }

                    $tabelle[$zahlweise][implode(',', $menge)] = $cent;
                }

                $preis = $zahlweise === ''
                    ? $offer->effectiveAmountCent()
                    : ($offer->pricingOption($zahlweise)['amount_cent'] ?? null);

                if (($tabelle[$zahlweise][''] ?? null) !== $preis) {
                    $differs = true;
                }
            }
        } catch (Throwable $e) {
            // Ein Korb, der sich nicht bauen laesst (Land, Betrag): die Seite
            // zeigt dann keine Zeile. Gebucht wird ohnehin erst, wenn der Korb
            // beim Bestellen dieselbe Pruefung besteht.
            Log::info('statamic-funnels: die erste Zahlung liess sich fuer die Kasse nicht ausrechnen.', [
                'offer' => $offer->handle,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        $zeile = $tabelle[$gewaehlt ?? ''] ?? reset($tabelle);
        $vorbelegt = array_values(array_filter($handles, function (string $handle) use ($bumps) {
            foreach ($bumps as $bump) {
                if ($bump['handle'] === $handle) {
                    return ($bump['preselected'] ?? false) === true;
                }
            }

            return false;
        }));
        sort($vorbelegt);

        $cent = $zeile[implode(',', $vorbelegt)] ?? $zeile[''] ?? null;

        return is_int($cent) ? ['cent' => $cent, 'table' => $tabelle, 'differs' => $differs] : null;
    }

    /**
     * Die Bumps neben dem Bestellknopf, mit ihren Regeln.
     *
     * `hidden` ist der Zustand beim ersten Zeichnen: zur vorbelegten
     * (ersten) Zahlweise und zu den vorausgewaehlten Bumps, nach einer
     * Ablehnung zu dem, was gewaehlt war. Ohne Skript bleibt
     * es dabei; mit Skript folgt es der Auswahl.
     *
     * @return list<array<string, mixed>>
     */
    protected function bumpsFor(FunnelStep $step, Offer $offer, ?FunnelVisit $visit): array
    {
        $returning = BumpRules::isReturning($visit);
        // Nach einer Ablehnung die gewaehlte Zahlweise, sonst die erste.
        $keys = array_column($offer->pricingOptions(), 'key');
        $gewaehlt = old('pricing_option');
        $option = in_array($gewaehlt, $keys, true) ? $gewaehlt : ($keys[0] ?? null);
        $angekreuzt = is_array(old('bumps')) ? array_values(array_filter(old('bumps'), 'is_string')) : null;

        $bumps = array_values(array_filter(
            $offer->bumpOffers(),
            fn (Offer $bump) => BumpRules::shownTo($step, $bump->handle, $returning),
        ));

        $regeln = [];

        foreach ($bumps as $bump) {
            $regeln[$bump->handle] = BumpRules::for($step, $bump->handle);
        }

        $vorbelegt = $angekreuzt ?? array_keys(array_filter($regeln, fn (array $r) => $r['preselected']));

        return array_map(function (Offer $bump) use ($regeln, $vorbelegt, $option, $angekreuzt, $step, $returning) {
            $regel = $regeln[$bump->handle];

            // Sichtbar, wenn die Zahlweise passt und der Bump, an dem er
            // haengt, angekreuzt ist, so wie die Seite aufgeht. Dieselbe
            // Pruefung wie beim Bestellen, nur mit der Auswahl beim Laden.
            $zeigen = in_array(
                $bump->handle,
                BumpRules::filter($step, array_values(array_unique(array_merge($vorbelegt, [$bump->handle]))), $option, $returning),
                true,
            );

            return [
                'handle' => $bump->handle,
                'name' => $bump->name,
                'headline' => $bump->headline ?: $bump->name,
                'body' => $bump->body,
                'amount' => $bump->amount(),
                'amount_local' => $bump->amountLocal(),
                'compare_at' => $bump->compareAt(),
                'compare_at_local' => $bump->compareAtLocal(),
                'currency' => $bump->currency(),
                // Nach einer Ablehnung, was angekreuzt war; sonst die Vorauswahl.
                'preselected' => $angekreuzt !== null
                    ? in_array($bump->handle, $angekreuzt, true) && $zeigen
                    : $regel['preselected'] && $zeigen,
                // Fuer das Skript: beim Einblenden wieder ankreuzen.
                'preselected_rule' => $regel['preselected'],
                'options' => implode(',', $regel['options']),
                'requires' => $regel['requires'],
                'hidden' => ! $zeigen,
                // Der eigene Verzicht fuer dieses Bump-Produkt (§ 356 Abs. 6 BGB):
                // ein zweiter Haken, nur sichtbar, solange dieser Bump gewaehlt ist.
                'waiver' => $waiver = Consent::bumpNeedsWaiver($bump),
                'waiver_text' => $waiver ? Consent::bumpWaiverText($bump) : '',
                // Nach einer Ablehnung bleibt der Haken, wie er war.
                'waiver_checked' => $waiver && in_array($bump->handle, array_filter((array) old('bump_waiver', []), 'is_string'), true),
            ];
        }, $bumps);
    }

    /**
     * Was die Kassenseite ueber den Rhythmus sagen muss, oder null.
     *
     * Gefragt wird der **Katalog**, nicht das Angebot. Beide antworten heute
     * dasselbe, aber der Katalog ist die Stelle, an der die Zahlung ihren Preis
     * holt — und eine Seite, die einen anderen Rhythmus nennt als den, der
     * abgebucht wird, ist genau der Fehler, den diese Angabe verhindern soll.
     *
     * Bei einer festen Anzahl steht die Gesamtsumme dabei. Bei einem Abo ohne
     * Ende nicht: sie steht erst fest, wenn gekuendigt wird, und eine erfundene
     * waere eine Preisangabe, die nicht stimmt.
     *
     * @return array<string, mixed>|null
     */
    protected function planFor(string $handle, ?string $currency): ?array
    {
        if (! class_exists(Subscriptions::class)) {
            return null;
        }

        $plan = app(Subscriptions::class)->planFor($handle);

        if (! $plan) {
            return null;
        }

        $rate = app(Catalogue::class)->find($handle)['amount_cent'] ?? null;
        $times = $plan['times'];
        $gesamt = is_int($rate) && is_int($times) ? $rate * $times : null;

        return [
            'interval' => $plan['interval'],
            'interval_label' => self::intervalLabel($plan['interval']),
            'times' => $times,
            // Wie viele Einzuege nach dem heutigen noch kommen. Ausgerechnet
            // hier und nicht in der Vorlage: „Danach 2 x 520 €" ist eine
            // Preisangabe, und Rechnen gehoert nicht in eine Seite, die kein
            // Test anfasst.
            'times_remaining' => is_int($times) ? max(0, $times - 1) : null,
            'trial_days' => $plan['trial_days'] ?: null,
            // Der Tag der ersten regulaeren Abbuchung, wenn eine Testphase
            // davorliegt: payments beginnt die Vereinbarung `trial_days` nach
            // der ersten Zahlung. Zur Anzeige „danach 65 EUR ab dem ...";
            // ohne Datum waere die Preisangabe unvollstaendig.
            'starts_on_local' => $plan['trial_days'] ? now()->addDays((int) $plan['trial_days'])->isoFormat('L') : null,
            'total' => $gesamt === null ? null : number_format($gesamt / 100, 2, '.', ''),
            'total_local' => Offer::localise($gesamt),
            'currency' => $currency,
        ];
    }

    /**
     * Der Rhythmus in Worten, oder unveraendert, wenn es dafuer keine gibt.
     *
     * Mollie nimmt „1 month", „3 months", „1 year" und einiges dazwischen. Fuer
     * die gelaeufigen steht eine Uebersetzung bereit; alles andere geht so
     * durch, wie der Anbieter es schreibt. Haesslicher als eine erfundene
     * Formulierung, und dafuer nie falsch — was hier steht, ist eine
     * Preisangabe.
     */
    protected static function intervalLabel(string $interval): string
    {
        $schluessel = 'statamic-funnels::messages.interval_'.trim($interval);
        $wort = __($schluessel);

        return is_string($wort) && $wort !== $schluessel ? $wort : trim($interval);
    }
}
