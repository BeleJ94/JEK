<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Audit;
use PHPUnit\Framework\TestCase;

/** Règles pures de l'audit des mouvements. */
final class AuditTest extends TestCase
{
    public function testComplianceAndGrade(): void
    {
        self::assertSame(100.0, Audit::compliance(0, 0));
        self::assertSame(90.0, Audit::compliance(10, 1));
        self::assertSame(66.7, Audit::compliance(3, 1));
        self::assertSame('good', Audit::grade(95.0));
        self::assertSame('watch', Audit::grade(94.9));
        self::assertSame('watch', Audit::grade(85.0));
        self::assertSame('alert', Audit::grade(84.9));
    }

    public function testChecksAreWellFormed(): void
    {
        foreach (Audit::CHECKS as $key => [$severity, $icon, $sql]) {
            self::assertContains($severity, Audit::SEVERITIES, $key);
            self::assertNotSame('', $icon);
            self::assertStringNotContainsString(':', $sql, "$key : aucun paramètre nommé (répété dans une même requête)");
        }
        // Le seuil de forte valeur est inséré comme nombre, jamais comme texte libre.
        self::assertStringContainsString('>= 1250.5000', Audit::condition('large', 1250.5));
        self::assertStringContainsString('>= 0.0001', Audit::condition('large', 0.0));
        self::assertSame(count(Audit::CHECKS), substr_count(Audit::flagsSql(10.0), ' IF((') + substr_count(Audit::flagsSql(10.0), '(IF(('));
        // L'indice ne compte que les exceptions : contrôles de gravité haute ou moyenne.
        foreach (Audit::keys() as $key) {
            $in = str_contains(Audit::anySql(10.0), Audit::condition($key, 10.0));
            self::assertSame(Audit::severity($key) !== 'low', $in, $key);
        }
    }

    /** Les gravités et le délai toléré sont recopiés dans jek-tables.js : ils doivent rester identiques. */
    public function testJavascriptMirrorsTheChecks(): void
    {
        $js = (string) file_get_contents(__DIR__ . '/../../../public/assets/js/jek-tables.js');
        preg_match('/var AUDIT_SEVERITY = (\{[^}]+\});/', $js, $m);
        $map = json_decode(preg_replace("/(\\w+):/", '"$1":', str_replace("'", '"', $m[1])), true);
        self::assertSame(array_map(static fn (array $c): string => $c[0], Audit::CHECKS), $map);
        self::assertStringContainsString('var AUDIT_BACKDATE_DAYS = ' . Audit::BACKDATE_DAYS . ';', $js);
    }
}
