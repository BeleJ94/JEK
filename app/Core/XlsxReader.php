<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Lecture minimale d'un classeur .xlsx (ZipArchive + XML), sans bibliothèque : valeurs des cellules (texte partagé,
 * texte en ligne, nombre, booléen, résultat de formule) par feuille. Les dates restent des nombres de série Excel
 * (voir serialToDate).
 */
final class XlsxReader
{
    /** @return array<string, array<int, array<int, string>>> feuille => ligne (1…) => colonne (0…) => valeur */
    public static function read(string $path): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \RuntimeException('not_xlsx');
        }
        try {
            $xml = static function (string $name) use ($zip): ?\SimpleXMLElement {
                $raw = $zip->getFromName($name);
                if ($raw === false) {
                    return null;
                }
                $doc = simplexml_load_string($raw, \SimpleXMLElement::class, LIBXML_NONET);

                return $doc === false ? null : $doc;
            };
            $workbook = $xml('xl/workbook.xml') ?? throw new \RuntimeException('not_xlsx');
            $rels = [];
            foreach ($xml('xl/_rels/workbook.xml.rels')?->Relationship ?? [] as $rel) {
                $rels[(string) $rel['Id']] = ltrim(str_replace('/xl/', '', (string) $rel['Target']), '/');
            }
            $strings = [];
            foreach ($xml('xl/sharedStrings.xml')?->si ?? [] as $si) {
                $strings[] = self::text($si);
            }
            $out = [];
            foreach ($workbook->sheets->sheet as $sheet) {
                $rid = (string) $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
                $target = $rels[$rid] ?? null;
                $data = $target !== null ? $xml('xl/' . $target) : null;
                $rows = [];
                foreach ($data?->sheetData->row ?? [] as $row) {
                    foreach ($row->c as $c) {
                        preg_match('/^([A-Z]+)(\d+)$/', (string) $c['r'], $m);
                        if ($m === []) {
                            continue;
                        }
                        $type = (string) $c['t'];
                        $value = match ($type) {
                            's' => $strings[(int) $c->v] ?? '',
                            'inlineStr' => self::text($c->is),
                            'b' => (string) $c->v === '1' ? '1' : '0',
                            default => (string) $c->v,
                        };
                        if ($value !== '') {
                            $rows[(int) $m[2]][self::column($m[1])] = $value;
                        }
                    }
                }
                $out[(string) $sheet['name']] = $rows;
            }

            return $out;
        } finally {
            $zip->close();
        }
    }

    /** Date Excel (nombre de jours depuis le 30/12/1899) ou texte jj/mm/aaaa / aaaa-mm-jj → Y-m-d ; sinon la valeur telle quelle. */
    public static function toDate(string $value): string
    {
        $value = trim($value);
        if (is_numeric($value) && (float) $value > 0) {
            return gmdate('Y-m-d', (int) round(((float) $value - 25569) * 86400));
        }
        if (preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})$#', $value, $m)) {
            return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        }

        return $value;
    }

    private static function column(string $letters): int
    {
        $n = 0;
        foreach (str_split($letters) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return $n - 1;
    }

    private static function text(?\SimpleXMLElement $node): string
    {
        if ($node === null) {
            return '';
        }
        if (isset($node->t)) {
            return (string) $node->t;
        }
        $s = '';
        foreach ($node->r ?? [] as $run) {
            $s .= (string) $run->t;
        }

        return $s;
    }
}
