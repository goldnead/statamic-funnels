<?php

namespace Goldnead\StatamicFunnels\Tests\Feature;

use Goldnead\StatamicFunnels\Models\FunnelStep;
use Goldnead\StatamicFunnels\Support\TrackingConsent;
use Goldnead\StatamicFunnels\Tests\Support\ConsentTagProbe;
use Goldnead\StatamicFunnels\Tests\Support\WalksAFunnel;
use Goldnead\StatamicFunnels\Tests\TestCase;
use Goldnead\StatamicPayments\Models\Payment;
use PHPUnit\Framework\Attributes\Test;

/**
 * Ein Danke-Schritt mit Weiterleitung darf den Kauf-Code nicht verschlucken.
 * Eine 302 fuehrt kein Skript aus: solange ein Code offen ist, kommt erst die
 * Seite und die Weiterleitung per `meta refresh`.
 */
class DankeRedirectTrackingTest extends TestCase
{
    use WalksAFunnel;

    protected const ZIEL = 'https://example.com/woanders?a=1&b=2';

    protected const REFRESH = '<meta http-equiv="refresh" content="2;url=https://example.com/woanders?a=1&amp;b=2">';

    protected function tearDown(): void
    {
        TrackingConsent::resolveUsing(null);

        parent::tearDown();
    }

    protected function kaufen(array $settings, string $ohneAddon = 'render'): Payment
    {
        TrackingConsent::resolveUsing(fn () => ['addon' => false, 'granted' => false]);
        config(['statamic-funnels.tracking.without_consent_addon' => $ohneAddon]);

        $this->kasse([], [], ['settings' => $settings]);
        FunnelStep::query()->where('node_key', 'finish_1')->firstOrFail()
            ->forceFill(['config' => ['headline' => 'Danke', 'redirect' => self::ZIEL]])->save();

        $this->bisZurKasse();
        $this->asVisitor()->post('/f/kurs/kasse/advance', ['accept' => '1', 'confirmed' => '1']);

        return $this->bezahlen(Payment::query()->firstOrFail());
    }

    #[Test]
    public function der_kauf_code_laeuft_vor_der_weiterleitung_und_nur_einmal(): void
    {
        $zahlung = $this->kaufen(['tracking_thanks' => '<script>window.kauf = "{order_id}";</script>']);

        $this->asVisitor()->get('/f/kurs/danke')->assertOk()
            ->assertSee('window.kauf = "'.$zahlung->id.'";', false)
            ->assertSee(self::REFRESH, false);

        // Beim zweiten Mal ist nichts mehr offen: sofort weiter wie bisher.
        $this->asVisitor()->get('/f/kurs/danke')->assertRedirect(self::ZIEL);
    }

    #[Test]
    public function mit_consent_addon_laeuft_der_code_geparkt_vor_der_weiterleitung(): void
    {
        $this->kaufen(['tracking_thanks' => '<script>window.kauf = 1;</script>']);
        TrackingConsent::resolveUsing(fn () => ['addon' => true, 'granted' => true]);
        ConsentTagProbe::register();

        $this->asVisitor()->get('/f/kurs/danke')->assertOk()
            ->assertSee('data-consent-service="meta_pixel">window.kauf = 1;</script>', false)
            ->assertSee(self::REFRESH, false);
    }

    #[Test]
    public function ohne_code_bleibt_es_bei_der_sofortigen_weiterleitung(): void
    {
        $this->kaufen([]);

        $this->asVisitor()->get('/f/kurs/danke')->assertRedirect(self::ZIEL);
    }

    #[Test]
    public function ohne_freigabe_bleibt_es_bei_der_sofortigen_weiterleitung(): void
    {
        $this->kaufen(['tracking_thanks' => '<script>window.kauf = 1;</script>'], 'block');

        $this->asVisitor()->get('/f/kurs/danke')->assertRedirect(self::ZIEL);
    }
}
