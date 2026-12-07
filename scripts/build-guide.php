<?php

declare(strict_types=1);

// The reviewed HTML is the source. Generate a searchable PDF with the standard PDF fonts.
$directory = dirname(__DIR__).'/docs';
$document = new DOMDocument();
$html = file_get_contents($directory.'/CCS-guide.html');
if (!$document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
    throw new RuntimeException('Guide HTML is unreadable.');
}
$xpath = new DOMXPath($document);
$blocks = [];
foreach ($xpath->query('//header/* | //section/*') as $node) {
    if ($node->nodeName === 'ul') {
        foreach ($xpath->query('./li', $node) as $item) {
            $blocks[] = ['li', trim($item->textContent)];
        }
    } elseif ($node->nodeName === 'figure') {
        $blocks[] = ['figure', $xpath->query('./img', $node)->item(0)->getAttribute('src')];
    } else {
        $blocks[] = [$node->nodeName, trim($node->textContent)];
    }
}
if (!$blocks || $blocks[0][0] !== 'h1') {
    throw new RuntimeException('The guide requires a title and sections.');
}
foreach ($xpath->query('//a[@href]') as $link) {
    $href = $link->getAttribute('href');
    if (str_starts_with($href, '#')) {
        if (!$document->getElementById(substr($href, 1))) {
            throw new RuntimeException("Missing guide section $href.");
        }
    } elseif (!str_starts_with($href, 'https://') && $href !== 'CCS-guide.pdf' && !is_file($directory.'/'.$href)) {
        throw new RuntimeException("Missing guide asset $href.");
    }
}

function pdfText(int $x, int $y, string $font, int $size, string $text, string $color, int $scale = 100, bool $smallCaps = false): string
{
    if (preg_match('/[^\x20-\x7E]/', $text)) {
        throw new RuntimeException('The built-in guide fonts support printable ASCII text.');
    }
    $escaped = strtr($text, ['\\'=>'\\\\', '('=>'\\(', ')'=>'\\)']);
    if ($smallCaps) {
        // Switching size within one text object lets the PDF font advance each run on the same baseline.
        $runs = preg_replace_callback('/[a-z]+/', static fn (array $match): string =>
            ") Tj /$font ".round($size * 0.8, 1)." Tf (".strtoupper($match[0]).") Tj /$font $size Tf (", $escaped);
        return "/Span << /ActualText ($escaped) >> BDC\nBT /$font $size Tf 100 Tz $color rg 1 0 0 1 $x $y Tm ($runs) Tj ET\nEMC\n";
    }
    return "BT /$font $size Tf $scale Tz $color rg 1 0 0 1 $x $y Tm ($escaped) Tj ET\n";
}

// Helvetica character widths in thousandths of an em, for printable ASCII.
function textWidth(string $text, int $size): float
{
    static $widths = [
        278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,
        556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,
        1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,
        667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,
        333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,
        556,556,333,500,278,556,500,722,500,500,500,334,260,334,584
    ];
    $width = 0;
    foreach (str_split($text) as $char) {
        $width += $widths[ord($char) - 32] ?? 1000;
    }
    return $width * $size / 1000;
}

function wrapProse(string $text, int $width): array
{
    $lines = [];
    $line = '';
    foreach (preg_split('/\s+/', $text) as $word) {
        $candidate = $line === '' ? $word : "$line $word";
        if ($line !== '' && textWidth($candidate, 11) > $width) {
            $lines[] = $line;
            $line = $word;
        } else {
            $line = $candidate;
        }
    }
    $lines[] = $line;
    return $lines;
}

// Draw the guide map from its SVG so labels remain searchable in the PDF.
function structureMap(string $path, int $top): string
{
    $svg = new DOMDocument();
    if (!$svg->load($path, LIBXML_NONET) || $svg->documentElement->getAttribute('viewBox') !== '0 0 504 387') {
        throw new RuntimeException('Unexpected architecture map dimensions.');
    }
    $rgb = static fn (string $hex): string => implode(' ', array_map(
        static fn (string $pair): string => sprintf('%.4F', hexdec($pair) / 255),
        str_split(substr($hex, 1), 2)
    ));
    $draw = "q 1 0 0 1 54 $top cm\n";
    foreach ($svg->getElementsByTagName('g') as $group) {
        foreach ($group->childNodes as $shape) {
            if (!$shape instanceof DOMElement) {
                continue;
            }
            $x = (int)$shape->getAttribute('x');
            $y = -(int)$shape->getAttribute('y');
            switch ($shape->localName) {
                case 'rect':
                    $w = (int)$shape->getAttribute('width');
                    $h = (int)$shape->getAttribute('height');
                    $draw .= $rgb($shape->getAttribute('fill')).' rg '.$rgb($shape->getAttribute('stroke')).' RG '
                        .$group->getAttribute('stroke-width')." w $x ".($y - $h)." $w $h re B\n";
                    break;
                case 'text':
                    $size = (int)$group->getAttribute('font-size');
                    $label = trim($shape->textContent);
                    $font = $group->getAttribute('font-weight') === 'bold' ? 'F2' : 'F1';
                    $draw .= pdfText((int)round($x - textWidth($label, $size) / 2), $y, $font, $size,
                        $label, $rgb($group->getAttribute('fill')));
                    break;
                case 'polyline':
                    $color = $rgb($group->getAttribute('stroke'));
                    $draw .= "$color RG $color rg ".$group->getAttribute('stroke-width')." w ";
                    $previousX = $previousY = 0;
                    foreach (explode(' ', $shape->getAttribute('points')) as $index => $point) {
                        [$endX, $svgY] = array_map('intval', explode(',', $point));
                        $endY = -$svgY;
                        $dx = $endX <=> $previousX;
                        $dy = $endY <=> $previousY;
                        $draw .= "$endX $endY ".($index === 0 ? 'm ' : 'l ');
                        $previousX = $endX;
                        $previousY = $endY;
                    }
                    // The SVG arrowhead is eight units long and eight units wide.
                    $baseX = $endX - 8 * $dx;
                    $baseY = $endY - 8 * $dy;
                    $draw .= "S $endX $endY m ".($baseX + 4 * $dy).' '.($baseY - 4 * $dx).' l '
                        .($baseX - 4 * $dy).' '.($baseY + 4 * $dx)." l h f\n";
                    break;
                default:
                    throw new RuntimeException('Unsupported structure map element: '.$shape->localName);
            }
        }
    }
    return $draw."Q\n";
}

$pages = [];
$stream = '';
$y = 0;
$ink = '0.09 0.20 0.27';
$green = '0.06 0.34 0.31';
$newPage = static function () use (&$pages, &$stream, &$y, $green): void {
    if ($stream !== '') {
        $pages[] = $stream;
    }
    $stream = pdfText(54, 751, 'F2', 10, 'CCS   /   USER GUIDE AND SPECIFICATION', $green);
    $stream .= "0.60 0.75 0.72 RG 54 739 m 558 739 l S\n";
    $stream .= pdfText(54, 35, 'F1', 9, 'CCS', $green);
    $stream .= pdfText(527, 35, 'F1', 9, (string)(count($pages) + 1), $green);
    $y = 700;
};
$newPage();
foreach ($blocks as [$tag, $value]) {
    if ($tag === 'h1' || $tag === 'h2' || $tag === 'h3') {
        if (($tag === 'h2' && $pages !== []) || ($tag === 'h2' && $y < 530) || $y < 139) {
            $newPage();
        }
        $size = ['h1'=>26, 'h2'=>21, 'h3'=>14][$tag];
        $stream .= pdfText(54, $y, 'F2', $size, $value, $green, smallCaps: $tag !== 'h1');
        $y -= $size + 10;
        continue;
    }
    if ($tag === 'figure') {
        if ($y - 387 < 65) {
            $newPage();
        }
        $stream .= structureMap($directory.'/'.$value, $y);
        $y -= 406;
        continue;
    }
    if ($tag === 'pre') {
        $lines = preg_split('/\R/', $value);
        $height = count($lines) * 13 + 18;
        if ($height <= 630 && $y - $height < 64) {
            $newPage();
        }
        foreach ($lines as $line) {
            if ($y < 69) {
                $newPage();
            }
            $stream .= '0.92 0.96 0.95 rg 54 '.($y - 4)." 504 13 re f\n";
            $scale = min(100, (int)floor(49000 / max(1, strlen($line) * 9 * 0.6)));
            $stream .= pdfText(61, $y, 'F3', 9, $line, $ink, $scale);
            $y -= 13;
        }
        $y -= 12;
        continue;
    }
    if ($tag !== 'p' && $tag !== 'li') {
        throw new RuntimeException("Unsupported guide block $tag.");
    }
    $x = $tag === 'li' ? 68 : 54;
    foreach (wrapProse($value, 558 - $x) as $i => $line) {
        if ($y < 70) {
            $newPage();
        }
        if ($tag === 'li' && $i === 0) {
            $stream .= pdfText(55, $y, 'F2', 11, '-', $green);
        }
        $stream .= pdfText($x, $y, 'F1', 11, $line, $ink);
        $y -= 15;
    }
    $y -= $tag === 'li' ? 5 : 11;
}
$pages[] = $stream;

$objects = [1=>'<< /Type /Catalog /Pages 2 0 R >>', 2=>''];
foreach (['Helvetica','Helvetica-Bold','Courier'] as $font) {
    $objects[] = "<< /Type /Font /Subtype /Type1 /BaseFont /$font >>";
}
$children = [];
foreach ($pages as $stream) {
    $page = count($objects) + 1;
    $content = $page + 1;
    $children[] = "$page 0 R";
    $objects[] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents $content 0 R "
        .'/Resources << /Font << /F1 3 0 R /F2 4 0 R /F3 5 0 R >> >> >>';
    $objects[] = '<< /Length '.strlen($stream)." >>\nstream\n".$stream.'endstream';
}
$objects[2] = '<< /Type /Pages /Count '.count($children).' /Kids ['.implode(' ', $children).'] >>';
$pdf = "%PDF-1.4\n";
$offsets = [];
foreach ($objects as $number => $body) {
    $offsets[] = strlen($pdf);
    $pdf .= "$number 0 obj\n$body\nendobj\n";
}
$start = strlen($pdf);
$count = count($objects) + 1;
$pdf .= "xref\n0 $count\n0000000000 65535 f \n";
foreach ($offsets as $offset) {
    $pdf .= sprintf("%010d 00000 n \n", $offset);
}
$pdf .= "trailer\n<< /Size $count /Root 1 0 R >>\nstartxref\n$start\n%%EOF\n";
$path = $directory.'/CCS-guide.pdf';
if (in_array('--check', $argv, true)) {
    if (!is_file($path) || file_get_contents($path) !== $pdf) {
        throw new RuntimeException('Regenerate the CCS guide PDF from its HTML source.');
    }
} elseif (file_put_contents($path, $pdf) !== strlen($pdf)) {
    throw new RuntimeException('Writing the guide PDF failed.');
}
echo count($pages)." guide pages verified.\n";
