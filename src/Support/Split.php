<?php

namespace Goldnead\StatamicFunnels\Support;

use Goldnead\StatamicFunnels\Models\FunnelStep;
use Goldnead\StatamicFunnels\Models\FunnelVisit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Showing two versions of a page and finding out which one works.
 *
 * The whole thing is one decision made once per visitor per step, and three
 * properties it has to have:
 *
 * 1. **Stable.** A visitor who reloads sees the same version. Splitting on
 *    every render would show somebody A, then B, then A again, and the numbers
 *    underneath would be about nothing.
 * 2. **Deterministic from what we already have.** The walk token, hashed with
 *    the step key. No extra cookie, no random number to store, and the same
 *    visitor lands the same way on a second device only if they carry the same
 *    walk — which is exactly the definition of "the same walk".
 * 3. **Recorded.** The variant is written onto the step's `entered` event, so
 *    the drop-off numbers can be split by it afterwards. A test that cannot be
 *    counted is a coin toss with extra steps.
 *
 * Splitting per *step* rather than per funnel is deliberate: it lets two tests
 * run at once without one deciding the other, and it means the hash of a token
 * that lands in A on one step is not the same token that lands in A everywhere.
 */
class Split
{
    public const A = 'a';

    public const B = 'b';

    /** Whether this step is running a test at all. */
    public static function running(FunnelStep $step): bool
    {
        $share = self::share($step);

        // 0 and 100 both mean "everybody sees one version", which is not a test
        // and should not be recorded as one.
        return $share > 0 && $share < 100 && self::hasVariant($step);
    }

    /**
     * How much of the traffic B is meant to get, as a whole percentage.
     *
     * Clamped rather than validated away: a site that typed 150 wants more B,
     * not an error, and a page that refused to render over a split percentage
     * would be a strange thing to explain.
     */
    public static function share(FunnelStep $step): int
    {
        $raw = $step->config('split_share');

        // Empty means off, and it used to mean 50.
        //
        // The README and the field help both say an empty share is no test.
        // The code said fifty-fifty — so somebody who wrote a B variant and
        // left the share for later sent half of everybody to a version they
        // believed unpublished. Nothing on the screen contradicted it, and the
        // numbers came back looking like a deliberate experiment.
        //
        // The other candidate was making the field mandatory once a variant
        // has content. Off is the less surprising answer: a half-finished
        // configuration should do nothing, not something.
        if ($raw === null || $raw === '') {
            return 0;
        }

        return max(0, min(100, (int) $raw));
    }

    /** Whether B is actually different from A. */
    protected static function hasVariant(FunnelStep $step): bool
    {
        foreach (['variant_entry', 'variant_template', 'variant_headline', 'variant_body'] as $key) {
            $value = $step->config($key);

            if (is_string($value) && trim($value) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Which version this visitor gets, decided once and remembered.
     *
     * Without a walk — a preview — the answer is A, and nothing is written. An
     * editor looking at their own funnel must not be counted into their own
     * experiment.
     */
    public static function variantFor(FunnelStep $step, ?FunnelVisit $visit): string
    {
        if (! self::running($step)) {
            return self::A;
        }

        // No walk, or a look (the dry run's page): A, and nothing is written.
        if (! $visit || ProbePreview::active()) {
            return self::A;
        }

        $meta = $visit->meta ?? [];
        $stored = $meta['variants'][$step->node_key] ?? null;

        if ($stored === self::A || $stored === self::B) {
            return $stored;
        }

        // Hier und nicht im Controller: die Fassung wird schon beim Ankommen
        // notiert ({@see FunnelWalk::enter()}), und wer vorher nicht auswertet,
        // gibt dem ersten Besucher nach voller Stichprobe noch die Verlierer-
        // Fassung.
        self::settle($step);

        // Steht ein Gewinner fest (F2), sehen neue Besucher nur noch ihn. Wer
        // schon eine Fassung hatte, behaelt sie: eine Seite, die mitten im Lauf
        // wechselt, waere ein zweiter Test, den niemand angelegt hat.
        $variant = self::winner($step) ?? self::decide((string) $visit->token, $step->node_key, self::share($step));

        $meta['variants'][$step->node_key] = $variant;
        $visit->forceFill(['meta' => $meta])->save();

        return $variant;
    }

    /**
     * Steht bei einem Test mit Automatik ein Gewinner fest? Gefragt hoechstens
     * alle zehn Minuten je Schritt: die Auswertung ist ein paar Abfragen, und
     * die muss nicht jeder Besucher bezahlen. Nie auf Kosten der Seite.
     */
    protected static function settle(FunnelStep $step): void
    {
        if (! SplitResults::auto($step)) {
            return;
        }

        try {
            if (Cache::add('statamic-funnels:split-decide:'.$step->funnel->id.':'.$step->node_key, true, 600)) {
                SplitResults::decide($step->funnel, $step);
            }
        } catch (Throwable $e) {
            Log::warning('statamic-funnels: der A/B-Test konnte nicht ausgewertet werden.', [
                'funnel' => $step->funnel?->handle,
                'step' => $step->node_key,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Die Fassung, die den Test gewonnen hat, oder null.
     *
     * Nur mit Automatik und nur, solange das Ziel dasselbe ist, fuer das sie
     * gewonnen hat. Wer das Ziel wechselt, will die Frage neu stellen.
     */
    public static function winner(FunnelStep $step): ?string
    {
        if (! SplitResults::auto($step)) {
            return null;
        }

        $variant = SplitResults::decision($step->funnel, $step)['variant'] ?? null;

        return $variant === self::A || $variant === self::B ? $variant : null;
    }

    /**
     * The coin, and it is not random.
     *
     * `crc32` over token and step gives a value spread evenly enough for this
     * and, unlike `random_int()`, gives the same answer twice — which is what
     * makes a reload show the same page without storing anything first. The
     * stored value above is a convenience and a record, not the source of truth.
     */
    protected static function decide(string $token, string $nodeKey, int $share): string
    {
        $bucket = crc32($token.':'.$nodeKey) % 100;

        return $bucket < $share ? self::B : self::A;
    }

    /**
     * The step's own fields, with B's overrides applied where B has any.
     *
     * Only the fields B actually sets are swapped. A test that changes one
     * headline should not silently blank the body, and requiring somebody to
     * copy every field into the variant to change one of them is how a test
     * ends up comparing two things that differ in ways nobody meant.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public static function apply(FunnelStep $step, string $variant, array $context): array
    {
        if ($variant !== self::B) {
            return $context;
        }

        foreach (['entry', 'template', 'headline', 'body'] as $field) {
            $value = $step->config('variant_'.$field);

            if (is_string($value) && trim($value) !== '') {
                $context[$field] = $value;
            }
        }

        return $context;
    }
}
