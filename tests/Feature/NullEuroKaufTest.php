<?php

namespace Goldnead\StatamicFunnels\Tests\Feature;

use Goldnead\StatamicFunnels\Events\FunnelOfferAccepted;
use Goldnead\StatamicFunnels\Models\FunnelStepEvent;
use Goldnead\StatamicFunnels\Tests\Support\WalksAFunnel;
use Goldnead\StatamicFunnels\Tests\TestCase;
use Goldnead\StatamicOffers\Models\Coupon;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\FollowUp;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;

/**
 * Ein Gutschein ueber 100 %: payments meldet „bezahlt“ noch innerhalb von
 * `Checkout::start`, also bevor der Besuch die Zahlung notiert hat. Der Lauf
 * muss trotzdem weiterruecken, ohne Fehler im Log.
 */
class NullEuroKaufTest extends TestCase
{
    use WalksAFunnel;

    #[Test]
    public function ein_kauf_ueber_null_euro_rueckt_den_lauf_weiter(): void
    {
        $this->kasse();
        Coupon::create(['code' => 'GESCHENK', 'name' => 'Geschenk', 'percent' => 100, 'active' => true]);
        $this->bisZurKasse();
        Log::spy();

        $this->asVisitor()->post('/f/kurs/kasse/advance', ['accept' => '1', 'confirmed' => '1', 'coupon' => 'GESCHENK'])
            ->assertRedirect();

        $this->assertSame(0, (int) Payment::query()->sole()->amount_cent);
        $this->assertSame('finish_1', $this->besuch()->current_node_key);
        $this->assertSame(1, $this->besuch()->events()->where('event', FunnelStepEvent::ACCEPTED)->count());
        Log::shouldNotHaveReceived('error');
    }

    /** Nach einem Käuferwechsel darf die verspätete Zahlung der ersten Person nicht bei der zweiten landen. */
    #[Test]
    public function eine_bezahlte_zahlung_die_der_besuch_vergessen_hat_wird_ihm_nicht_gutgeschrieben(): void
    {
        $this->kasse();
        $this->bisZurKasse();
        $this->asVisitor()->post('/f/kurs/kasse/advance', ['accept' => '1', 'confirmed' => '1']);
        $this->besuch()->forceFill(['payment_id' => null, 'meta' => []])->save();

        $this->bezahlen(Payment::query()->sole());

        $this->assertSame(0, $this->besuch()->events()->where('event', FunnelStepEvent::ACCEPTED)->count());
    }

    /** Der Ein-Klick-Weg bucht selbst; der Listener darf nicht ein zweites Mal melden. */
    #[Test]
    public function ein_ein_klick_kauf_ueber_null_euro_wird_nur_einmal_gemeldet(): void
    {
        if ((new \ReflectionMethod(FollowUp::class, 'accept'))->getNumberOfParameters() < 6) {
            $this->markTestSkipped('statamic-payments ohne Rabatt im Ein-Klick-Weg.');
        }

        config()->set('statamic-payments.follow_up.enabled', true);
        config()->set('statamic-payments.follow_up.collect_mandate', true);
        $this->zweiteKasse($this->kasse());
        Coupon::create(['code' => 'GESCHENK', 'name' => 'Geschenk', 'percent' => 100, 'active' => true]);
        $this->bisZurKasse();
        $this->asVisitor()->post('/f/kurs/kasse/advance', ['accept' => '1', 'confirmed' => '1']);
        $this->bezahlen(Payment::query()->sole());
        Event::fake([FunnelOfferAccepted::class]);

        $this->asVisitor()->get('/f/kurs/zusatz');
        $this->asVisitor()->post('/f/kurs/zusatz/advance', ['accept' => '1', 'confirmed' => '1', 'coupon' => 'GESCHENK'])->assertRedirect();

        $upsell = Payment::query()->latest('id')->firstOrFail();
        $this->assertNotNull($upsell->parent_payment_id, 'kein Ein-Klick-Kauf');
        $this->assertSame(0, (int) $upsell->amount_cent);
        Event::assertDispatchedTimes(FunnelOfferAccepted::class, 1);
    }
}
