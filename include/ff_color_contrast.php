<?php
/**
 * Lesbare Schriftfarben nach WCAG 2.2 (Kontrast mindestens 4,5:1).
 *
 * Kachel- und Schriftfarben der Speisekarte stellt der Admin frei ein. Manche Kombinationen sind
 * im Festzelt kaum lesbar (z. B. weiß auf Hellblau, weiß auf dem Wenig-Bestand-Orange).
 * ff_color_readable() ändert die gewählte Schriftfarbe nur, wenn sie zu schwach ist, und dann so
 * wenig wie möglich: Sie wird schrittweise abgedunkelt bzw. aufgehellt, der Farbton bleibt.
 */
declare(strict_types=1);

if (!function_exists('ff_color_rgb')) {
    /** '#RGB' oder '#RRGGBB' → [r, g, b]; null bei ungültiger Angabe. */
    function ff_color_rgb(string $hex): ?array
    {
        $h = ltrim(trim($hex), '#');
        if (preg_match('/^[0-9a-fA-F]{3}$/', $h)) {
            $h = $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2];
        }
        if (!preg_match('/^[0-9a-fA-F]{6}$/', $h)) {
            return null;
        }
        return [hexdec(substr($h, 0, 2)), hexdec(substr($h, 2, 2)), hexdec(substr($h, 4, 2))];
    }

    function ff_color_luminance(array $rgb): float
    {
        $c = array_map(static function ($v): float {
            $v /= 255;
            return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }, $rgb);
        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    }

    function ff_color_contrast(string $a, string $b): float
    {
        $ra = ff_color_rgb($a);
        $rb = ff_color_rgb($b);
        if ($ra === null || $rb === null) {
            return 21.0;
        }
        $la = ff_color_luminance($ra);
        $lb = ff_color_luminance($rb);
        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    /**
     * Schriftfarbe $fg auf Hintergrund $bg lesbar machen.
     * Liegt $fg auf der falschen Seite (hell auf hellem Grund), wird die Standardfarbe der Seite
     * gewählt (#0f172a bzw. #ffffff), sonst wird $fg in 5-%-Schritten Richtung Schwarz/Weiß gemischt.
     */
    function ff_color_readable(string $fg, string $bg, float $min = 4.5): string
    {
        $rf = ff_color_rgb($fg);
        $rb = ff_color_rgb($bg);
        if ($rf === null || $rb === null || ff_color_contrast($fg, $bg) >= $min) {
            return $fg;
        }
        $bgLum = ff_color_luminance($rb);
        // Schwarz oder Weiß – was auf diesem Grund mehr Kontrast hat
        $towardsDark = (($bgLum + 0.05) / 0.05) >= (1.05 / ($bgLum + 0.05));
        $fgLum = ff_color_luminance($rf);
        if ($towardsDark ? $fgLum > $bgLum : $fgLum < $bgLum) {
            return $towardsDark ? '#0f172a' : '#ffffff';
        }
        $target = $towardsDark ? [0, 0, 0] : [255, 255, 255];
        for ($step = 1; $step <= 20; $step++) {
            $t = $step / 20;
            $mix = [];
            for ($i = 0; $i < 3; $i++) {
                $mix[] = (int) round($rf[$i] + ($target[$i] - $rf[$i]) * $t);
            }
            $hex = sprintf('#%02x%02x%02x', $mix[0], $mix[1], $mix[2]);
            if (ff_color_contrast($hex, $bg) >= $min) {
                return $hex;
            }
        }
        return $towardsDark ? '#000000' : '#ffffff';
    }
}
