<?php

declare(strict_types=1);

namespace Reflag\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Reflag\Internal\Compat;

/** Context flattening must produce the same strings as the reference evaluator's JSON.stringify. */
final class CompatTest extends TestCase
{
    public function testCompositeListElementsKeepLineTerminatorsUnescaped(): void
    {
        $flat = Compat::flattenContext(['company' => ['tags' => [(object) ['b' => "x\u{2028}y\u{2029}"], 'plain']]]);

        // JSON.stringify leaves U+2028/U+2029 as is; json_encode escapes them by default.
        $this->assertSame(["{\"b\":\"x\u{2028}y\u{2029}\"}", 'plain'], $flat['company.tags']);
    }

    /** Number() trims every ECMAScript whitespace and line terminator character, not just ASCII ones. */
    public function testParseNumberTrimsLikeJavaScript(): void
    {
        foreach (["\u{3000}5", "\u{2003} 5", "\u{2028}5", "\u{00A0}5\u{FEFF}", "\u{1680}5\u{205F}", "\t5\n", "\v5\f"] as $text) {
            $this->assertSame(5.0, Compat::parseNumber($text), json_encode($text));
        }

        $this->assertSame(0.0, Compat::parseNumber("\u{3000}"));
        $this->assertNan(Compat::parseNumber("\u{200B}5")); // zero-width space is not whitespace
        $this->assertNan(Compat::parseNumber("5\xFF"));
    }

    public function testLowerMatchesJavaScriptIncludingFinalSigma(): void
    {
        $this->assertSame('σας', Compat::lower('ΣΑΣ'));
        $this->assertSame('σ', Compat::lower('Σ'));
        $this->assertSame('οδυσσεύς και', Compat::lower('ΟΔΥΣΣΕΎΣ ΚΑΙ'));
        $this->assertSame('straße i̇stanbul ǆ', Compat::lower('STRAßE İstanbul ǅ'));
    }
}
