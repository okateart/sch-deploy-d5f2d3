<?php
namespace Grav\Plugin\Panel;

/**
 * Sanityzator HTML z edytora WYSIWYG – BIAŁA LISTA po stronie serwera (nie ufamy przeglądarce).
 *
 * Dozwolone: akapity, śródtytuły (h2–h4), pogrubienie/kursywa/podkreślenie/przekreślenie, listy, cytat, linia, tabele,
 * linki (http/https/mailto/tel/względne; klasa tylko „btn btn-primary” / „btn btn-line”), obrazy (http/https/względne),
 * <span style="color/background-color/text-decoration"> oraz <p style="text-align">, osadzenie <div class="embed"><iframe>
 * wyłącznie z Map Google / YouTube / Vimeo (https). Wszystko inne (skrypty, style, zdarzenia on*, javascript:, data:, formularze…)
 * jest usuwane. Wynik: bloki oddzielone pustą linią, bez pustych linii wewnątrz bloków – bezpieczny dla Markdown w Gravie.
 */
final class Sanitizer
{
    private const BLOCK = ['p','h2','h3','h4','ul','ol','blockquote','hr','table','div','pre'];
    private const DROP = ['script','style','iframe','object','embed','form','input','button','textarea','select','option','svg','math','link','meta','head','title','noscript','template','base','audio','video','source','canvas','frame','frameset','applet','xml'];
    private const MAP = ['b' => 'strong', 'i' => 'em', 'strike' => 's', 'del' => 's', 'h1' => 'h2', 'h5' => 'h4', 'h6' => 'h4'];
    private const KEEP = ['p','h2','h3','h4','br','hr','strong','em','u','s','sub','sup','ul','ol','li','blockquote','pre','code','table','thead','tbody','tfoot','tr','th','td','a','img','span','div','cite'];
    private const BTN = ['btn btn-primary', 'btn btn-line', 'btn btn-soft', 'btn btn-link', 'btn'];
    /** t357u: klasy bloków motywu w treści stron (karty kontaktu kk-*, wesprzyj ws-*, fakty sn-*, kontakt kt-*). */
    private const THEME_CLS = '/^(kk|ws|sn|kt)(-[a-z0-9]+)*$/';

    /** Zwraca tylko dozwolone klasy motywu (np. „kk-btn kk-btn-tel”). */
    private static function themeClasses(string $cls): string
    {
        $ok = [];
        foreach (preg_split('/\s+/', trim($cls)) ?: [] as $c) if ($c !== '' && preg_match(self::THEME_CLS, $c)) $ok[] = $c;
        return implode(' ', array_unique($ok));
    }
    private const EMBED_HOSTS = '~^https://(www\.google\.com/maps/embed|maps\.google\.com/maps|www\.google\.com/maps|www\.youtube\.com/embed/|www\.youtube-nocookie\.com/embed/|player\.vimeo\.com/video/)~i';

    public static function clean(string $html): string
    {
        $html = trim($html);
        if ($html === '') return '';
        $prev = libxml_use_internal_errors(true);
        $doc = new \DOMDocument('1.0', 'UTF-8');
        $doc->loadHTML('<?xml encoding="UTF-8"><body><div id="__root">' . $html . '</div></body>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $root = $doc->getElementById('__root');
        if (!$root) return '';
        self::walk($doc, $root, false);
        self::wrapInline($doc, $root);
        $out = [];
        foreach ($root->childNodes as $n) {
            $s = self::render($doc, $n);
            if ($s !== '') $out[] = $s;
        }
        return implode("\n\n", $out);
    }

    /** Zwykły tekst → HTML (akapity), do wczytania starych opisów bez znaczników do edytora. */
    public static function fromPlain(string $t): string
    {
        $t = trim(str_replace("\r\n", "\n", $t));
        if ($t === '') return '';
        $o = [];
        foreach (preg_split('/\n{2,}/', $t) as $para) $o[] = '<p>' . nl2br(htmlspecialchars(trim($para), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false) . '</p>';
        return implode("\n\n", $o);
    }

    /** Czy tekst zawiera znaczniki blokowe/tekstowe (czyli jest już HTML-em z edytora). */
    public static function looksHtml(string $s): bool
    {
        return (bool)preg_match('~<(p|h[1-6]|ul|ol|div|blockquote|table|br|strong|em|span|a|img)\b~i', $s);
    }

    /** Tekst bez znaczników (do opisów w dymkach, wyszukiwania, JSON). */
    public static function plain(string $s): string
    {
        if (!self::looksHtml($s)) return trim($s);
        $s = preg_replace('~</(p|h[1-6]|li|blockquote|tr)>|<br\s*/?>~i', "\n", $s);
        $s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = str_replace("\xC2\xA0", ' ', $s);
        return trim(preg_replace("/[ \t]+/", ' ', preg_replace("/\n{3,}/", "\n\n", $s)));
    }

    /* ----------------------------------------------------------------- */

    private static function walk(\DOMDocument $doc, \DOMNode $node, bool $inEmbed): void
    {
        foreach (iterator_to_array($node->childNodes) as $c) {
            if ($c->nodeType === XML_TEXT_NODE) continue;
            if ($c->nodeType !== XML_ELEMENT_NODE) { $node->removeChild($c); continue; } // komentarze, PI, CDATA
            $tag = strtolower($c->nodeName);
            $tag = self::MAP[$tag] ?? $tag;
            if ($tag === 'iframe') {
                if (!$inEmbed || !self::cleanIframe($c)) { $node->removeChild($c); }
                continue;
            }
            if ($tag === 'button' && $c instanceof \DOMElement && preg_match('/(^|\s)ws-kopiuj(\s|$)/', (string)$c->getAttribute('class'))) {
                $txt = trim($c->textContent) !== '' ? trim($c->textContent) : 'Kopiuj';
                while ($c->firstChild) $c->removeChild($c->firstChild);
                $c->appendChild($doc->createTextNode($txt));
                self::attrs($c, ['type' => 'button', 'class' => 'ws-kopiuj', 'data-kopiuj' => 'data-kopiuj']);
                continue;
            }
            if (in_array($tag, self::DROP, true)) { $node->removeChild($c); continue; }
            if (!in_array($tag, self::KEEP, true)) { // nieznany znacznik: zostaw zawartość
                self::walk($doc, $c, $inEmbed);
                while ($c->firstChild) $node->insertBefore($c->firstChild, $c);
                $node->removeChild($c);
                continue;
            }
            if ($tag === 'div') {
                $cls = trim((string)$c->getAttribute('class'));
                $tcls = self::themeClasses($cls);
                if ($tcls !== '' && $cls !== 'embed') { // blok motywu (np. karta kontaktu) → zostaje z klasami
                    self::attrs($c, ['class' => $tcls]);
                    self::walk($doc, $c, $inEmbed);
                    if (!$c->hasChildNodes()) $node->removeChild($c);
                    continue;
                }
                if ($cls !== 'embed') { // zwykły div → zawartość (akapity)
                    self::walk($doc, $c, $inEmbed);
                    while ($c->firstChild) $node->insertBefore($c->firstChild, $c);
                    $node->removeChild($c);
                    continue;
                }
                self::attrs($c, ['class' => 'embed']);
                self::walk($doc, $c, true);
                if (!$c->getElementsByTagName('iframe')->length) $node->removeChild($c);
                continue;
            }
            if ($tag !== strtolower($c->nodeName)) { // b→strong itd.
                $n = $doc->createElement($tag);
                while ($c->firstChild) $n->appendChild($c->firstChild);
                $node->replaceChild($n, $c);
                $c = $n;
            }
            self::attrs($c, null);
            if ($c->parentNode === null) continue; // atrybuty usunęły element (np. obraz bez poprawnego adresu)
            self::walk($doc, $c, $inEmbed);
            if ($tag === 'a' && !$c->hasAttribute('href')) { // link bez poprawnego adresu → sam tekst
                while ($c->firstChild) $node->insertBefore($c->firstChild, $c);
                $node->removeChild($c);
            }
        }
    }

    private static function cleanIframe(\DOMElement $f): bool
    {
        $src = trim($f->getAttribute('src'));
        $src = preg_replace('~^http://(maps\.google\.com|www\.google\.com|www\.youtube\.com|www\.youtube-nocookie\.com|player\.vimeo\.com)~i', 'https://$1', $src);
        $src = html_entity_decode($src, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (!preg_match(self::EMBED_HOSTS, $src)) return false;
        $keep = ['src' => $src, 'title' => $f->getAttribute('title'), 'loading' => 'lazy', 'allowfullscreen' => $f->hasAttribute('allowfullscreen') ? 'allowfullscreen' : ''];
        foreach (['width', 'height'] as $a) if (preg_match('/^\d{1,4}%?$/', trim($f->getAttribute($a)))) $keep[$a] = trim($f->getAttribute($a));
        self::attrs($f, $keep, true);
        return true;
    }

    /** Czyści atrybuty. $force: ustawia dokładnie podane (iframe/embed). */
    private static function attrs(\DOMElement $e, ?array $force, bool $isForced = false): void
    {
        $tag = strtolower($e->nodeName);
        $old = [];
        foreach (iterator_to_array($e->attributes) as $a) $old[strtolower($a->nodeName)] = $a->nodeValue;
        foreach (array_keys($old) as $n) $e->removeAttribute($n);
        if ($force !== null) { foreach ($force as $k => $v) if ($v !== '') $e->setAttribute($k, $v); return; }
        $set = [];
        switch ($tag) {
            case 'a':
                $href = self::url($old['href'] ?? '', true);
                if ($href !== '') $set['href'] = $href;
                if (!empty($old['title'])) $set['title'] = $old['title'];
                $cls = trim(preg_replace('/\s+/', ' ', $old['class'] ?? ''));
                if (in_array($cls, self::BTN, true)) $set['class'] = $cls;
                elseif (($tc = self::themeClasses($cls)) !== '') $set['class'] = $tc;
                if (($old['target'] ?? '') === '_blank') { $set['target'] = '_blank'; $set['rel'] = 'noopener noreferrer'; }
                break;
            case 'img':
                $src = self::url($old['src'] ?? '', false);
                if ($src === '') { $e->parentNode && $e->parentNode->removeChild($e); return; }
                $set['src'] = $src;
                $set['alt'] = $old['alt'] ?? '';
                if (!empty($old['title'])) $set['title'] = $old['title'];
                foreach (['width', 'height'] as $d) if (isset($old[$d]) && preg_match('/^\d{1,4}$/', $old[$d])) $set[$d] = $old[$d];
                // t354u: klasy położenia i rozmiaru grafiki oraz bezpieczna szerokość w px lub %
                $okImg = ['img-lewo', 'img-prawo', 'img-srodek', 'img-maly', 'img-sredni', 'img-duzy', 'img-pelny'];
                $cls = array_values(array_intersect(preg_split('/\s+/', trim((string)($old['class'] ?? ''))) ?: [], $okImg));
                if ($cls) $set['class'] = implode(' ', $cls);
                if (!empty($old['style']) && preg_match('/(?:^|;)\s*width\s*:\s*(\d{2,4})(px|%)\s*(?:;|$)/i', (string)$old['style'], $wm)) {
                    $num = (int)$wm[1]; $unit = strtolower($wm[2]);
                    if (($unit === 'px' && $num >= 40 && $num <= 1200) || ($unit === '%' && $num >= 15 && $num <= 100)) $set['style'] = 'width:' . $num . $unit;
                }
                break;
            case 'span':
                $st = self::style($old['style'] ?? '', ['color', 'background-color', 'text-decoration']);
                if ($st !== '') $set['style'] = $st;
                if (($tc = self::themeClasses($old['class'] ?? '')) !== '') $set['class'] = $tc;
                break;
            case 'p': case 'h2': case 'h3': case 'h4': case 'li': case 'td': case 'th':
                $st = self::style($old['style'] ?? '', ['text-align']);
                if ($st !== '') $set['style'] = $st;
                if (($tc = self::themeClasses($old['class'] ?? '')) !== '') $set['class'] = $tc;
                if (in_array($tag, ['td', 'th'], true)) foreach (['colspan', 'rowspan'] as $d) if (isset($old[$d]) && preg_match('/^\d{1,2}$/', $old[$d])) $set[$d] = $old[$d];
                break;
            case 'ul':
                if (($tc = self::themeClasses($old['class'] ?? '')) !== '') $set['class'] = $tc;
                break;
            case 'ol':
                if (isset($old['start']) && preg_match('/^\d{1,3}$/', $old['start'])) $set['start'] = $old['start']; // numeracja zaczynająca się od 2, 3…
                break;
            case 'table':
                $set['class'] = 'tabela';
                break;
        }
        foreach ($set as $k => $v) $e->setAttribute($k, $v);
        if ($tag === 'span' && !$e->hasAttribute('style') && !$e->hasAttribute('class')) { // pusty span → zawartość
            $p = $e->parentNode;
            if ($p) { while ($e->firstChild) $p->insertBefore($e->firstChild, $e); $p->removeChild($e); }
        }
    }

    private static function url(string $u, bool $link): string
    {
        $u = trim(html_entity_decode($u, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($u === '') return '';
        $probe = strtolower(preg_replace('/[\x00-\x20\x7f]+/', '', $u));
        if (preg_match('/^([a-z][a-z0-9+.\-]*):/', $probe, $m)) {
            $ok = $link ? ['http', 'https', 'mailto', 'tel'] : ['http', 'https'];
            if (!in_array($m[1], $ok, true)) return '';
        }
        if (strpos($probe, '//') === 0 && !$link) return ''; // schemat-względny dla obrazów: odrzuć
        return $u;
    }

    private static function style(string $css, array $allowed): string
    {
        $out = [];
        foreach (explode(';', $css) as $decl) {
            if (strpos($decl, ':') === false) continue;
            [$p, $v] = array_map('trim', explode(':', $decl, 2));
            $p = strtolower($p); $v = strtolower($v);
            if (!in_array($p, $allowed, true)) continue;
            $ok = false;
            if ($p === 'color' || $p === 'background-color') {
                $ok = (bool)preg_match('/^(#[0-9a-f]{3,8}|rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}\s*(,\s*(0|1|0?\.\d+)\s*)?\)|[a-z]{3,20}|transparent)$/', $v);
                if ($v === 'inherit' || $v === 'expression') $ok = false;
            } elseif ($p === 'text-align') $ok = in_array($v, ['left', 'center', 'right', 'justify'], true);
            elseif ($p === 'text-decoration') $ok = in_array($v, ['underline', 'line-through', 'underline line-through', 'none'], true);
            if ($ok) $out[$p] = $v;
        }
        $s = '';
        foreach ($out as $p => $v) $s .= $p . ': ' . $v . '; ';
        return trim($s);
    }

    /** Ciągi tekstu/elementy tekstowe na najwyższym poziomie opakowuje w <p>. */
    private static function wrapInline(\DOMDocument $doc, \DOMElement $root): void
    {
        $p = null;
        foreach (iterator_to_array($root->childNodes) as $c) {
            $isBlock = $c->nodeType === XML_ELEMENT_NODE && in_array(strtolower($c->nodeName), self::BLOCK, true);
            if ($isBlock) { $p = null; continue; }
            if ($c->nodeType === XML_TEXT_NODE && trim($c->nodeValue, " \t\r\n\xC2\xA0") === '' ) { if ($p === null) $root->removeChild($c); continue; }
            if ($p === null) { $p = $doc->createElement('p'); $root->insertBefore($p, $c); }
            $p->appendChild($c);
        }
    }

    private static function render(\DOMDocument $doc, \DOMNode $n): string
    {
        if ($n->nodeType !== XML_ELEMENT_NODE) return '';
        $tag = strtolower($n->nodeName);
        if (in_array($tag, ['p', 'h2', 'h3', 'h4', 'li'], true) && trim(self::textOf($n)) === '' && !$n->getElementsByTagName('img')->length) return ''; // pusty akapit
        $s = $doc->saveHTML($n);
        $s = preg_replace_callback('/&#(x[0-9a-f]+|\d+);/i', function ($m) {
            $cp = strtolower($m[1][0]) === 'x' ? hexdec(substr($m[1], 1)) : (int)$m[1];
            return in_array($cp, [34, 38, 39, 60, 62, 160], true) || $cp < 32 ? $m[0] : mb_chr($cp, 'UTF-8');
        }, $s);
        if ($tag !== 'pre') $s = preg_replace('/\s*\n\s*/', ' ', $s);
        $s = preg_replace('/(<br\s*\/?>)\s+/i', '$1', $s);
        return trim($s);
    }

    private static function textOf(\DOMNode $n): string
    {
        return str_replace("\xC2\xA0", ' ', $n->textContent);
    }
}
