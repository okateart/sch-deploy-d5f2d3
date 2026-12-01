<?php
namespace Grav\Theme;

use Grav\Common\Theme;

/**
 * Motyw portalu Społeczności Chrześcijańskiej Puławska.
 * Szablony są w Twig. Klasa dodaje funkcję asset_ver(), która zwraca czas modyfikacji pliku motywu
 * (np. asset_ver('theme://css/portal.css')). Szablon dokleja go do adresu CSS/JS jako ?v=...,
 * dzięki czemu po każdej zmianie pliku przeglądarki i pośredniki pobierają nową wersję zamiast starej z cache.
 */
class Schpulawska extends Theme
{
    public static function getSubscribedEvents(): array
    {
        return [
            'onTwigInitialized' => ['onTwigInitialized', 0],
        ];
    }

    public function onTwigInitialized(): void
    {
        $this->grav['twig']->twig()->addFunction(new \Twig\TwigFunction('asset_ver', [$this, 'assetVersion']));
    }

    /** Czas modyfikacji pliku (jako liczba) albo 0, gdy pliku nie ma. */
    public function assetVersion(string $uri): int
    {
        $path = $this->grav['locator']->findResource($uri, true);
        return ($path && is_file($path)) ? (int)filemtime($path) : 0;
    }
}
