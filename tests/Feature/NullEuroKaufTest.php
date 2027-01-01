<?php

namespace Goldnead\StatamicFunnels\Tests\Feature;

use Goldnead\StatamicFunnels\Models\FunnelStepEvent;
use Goldnead\StatamicFunnels\Tests\Support\WalksAFunnel;
use Goldnead\StatamicFunnels\Tests\TestCase;
use Goldnead\StatamicOffers\Models\Coupon;
use Goldnead\StatamicPayments\Models\Payment;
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
}
