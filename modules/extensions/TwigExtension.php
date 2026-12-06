<?php

namespace extensions;

use Craft;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\helpers\App;
use DateTime;
use extensions\jobs\NotifyUmami;
use extensions\library\ImageNode;
use helpers\utils\SyntaxHighlighter;
use mmikkel\retcon\library\RetconDom;
use mmikkel\retcon\Retcon;
use Twig\TwigFilter;
use Twig\TwigFunction;

class TwigExtension extends \Twig\Extension\AbstractExtension
{
    public function getFunctions()
    {
        return [
            new TwigFunction('percentThroughDay', [$this, 'percentThroughDay']),
            new TwigFunction('sortByYear', [$this, 'sortByYear']),
            new TwigFunction('trackPageview', [$this, 'trackPageview']),
        ];
    }

    public function percentThroughDay($time = null)
    {
        $start = strtotime("today");
        $end = strtotime("tomorrow");
        $now = time();
        if ($time) {
            $now = (new DateTime($time))->format('U');
        }
        $secondstoday = $end - $start;
        $secondselapsed = $now - $start;
        return $secondselapsed / $secondstoday;
    }

    public function trackPageview()
    {
        if (App::env('ENVIRONMENT') === 'dev') {
            return;
        }

        if (Craft::$app->user->identity) {
            return;
        }

        \craft\helpers\Queue::push(new NotifyUmami([
            "url" => Craft::$app->request->url,
            "ip" => Craft::$app->request->userIP,
            "userAgent" => Craft::$app->request->userAgent,
            "referrer" => Craft::$app->request->referrer,
            "host" => Craft::$app->request->hostName,
            "screen" => $this->getViewport(),
        ]));
    }

    protected function getViewport()
    {
        $mobileDetect = new \Detection\MobileDetect();

        if ($mobileDetect->isTablet()) {
            return "768x1024";
        }

        if ($mobileDetect->isMobile()) {
            return "375x812";
        }

        return "1920x1280";
    }

    public function getFilters()
    {
        return [
            new TwigFilter('syntaxHighlight', [$this, 'syntaxHighlight']),
            new TwigFilter('srcset', [$this, 'srcset']),
            new TwigFilter('groupFigures', [$this, 'groupFigures']),
            new TwigFilter('ratings', [$this, 'ratings']),
        ];
    }

    /**
     * @param Entry[] $entries
     */
    public function sortByYear($entries)
    {
        $hash = [];

        foreach ($entries as $entry) {
            $year = $entry->postDate->format('Y');
            $month = $entry->postDate->format('F');
            $hash[$year] = $hash[$year] ?? [];
            $hash[$year][$month] = $hash[$year][$month] ?? [];
            $hash[$year][$month][] = $entry;
        }

        return $hash;
    }

    public function syntaxHighlight($string)
    {
        if (empty($string)) {
            return $string;
        }

        return SyntaxHighlighter::highlight($string);
    }

    public function ratings($string)
    {
        if (empty($string)) {
            return $string;
        }

        $renderStars = function ($matches) use ($string) {
            if (! $matches) {
                return $string;
            }

            return Craft::$app->getView()->renderTemplate('_partials/stars', ['count' => $matches[1]]);
        };

        return preg_replace_callback('/(\d)\/5 stars\.?/i', $renderStars, $string);
    }

    public function srcset($string)
    {
        if (empty($string)) {
            return $string;
        }

        $dom = new RetconDom($string);
        $elements = $dom->filter('img:not([src$=".gif"])');

        foreach ($elements as $element) {
            $element->setAttribute("loading", "lazy");

            $image = new ImageNode($element);
            $asset = $image->getAsset();

            if (!$asset) {
                continue;
            }

            $image->processNode($asset);

            // Generate and set alt text if needed
            // if (!$element->getAttribute('alt')) {
            //     $altText = $this->altTextGenerator->generateAltText($asset);
            //     if ($altText) {
            //         $element->setAttribute('alt', $altText);
            //     }
            // }
        }

        return $dom->getHtml();
    }

    public function groupFigures($string)
    {
        if (empty($string)) {
            return $string;
        }

        $dom = new RetconDom($string);
        /** @var \DOMElement[] */
        $elements = $dom->filter("retcon > * ");
        $parent = $dom->filter("retcon")[0];
        $wrapperNode = null;
        foreach ($elements as $node) {
            if ($node->nodeName !== "figure") {
                $wrapperNode = null;
                continue;
            }

            $ratio = null;

            /** @var \DOMElement */
            $img = $node->firstElementChild;
            if ($img && $img->nodeName === 'video') {
                $src = $img->getAttribute('src');

                // These must be present when the HTML is parsed: with preload set,
                // iOS Safari starts loading straight away and decides then whether
                // playback is inline, before video.js gets a chance to add them.
                $img->setAttribute('playsinline', '');
                $img->setAttribute('webkit-playsinline', '');
                $img->setAttribute('muted', '');

                if (!$img->getAttribute('type')) {
                    $ext = strtolower(pathinfo(parse_url($src, PHP_URL_PATH), PATHINFO_EXTENSION));
                    $mimeTypes = ['mov' => 'video/quicktime', 'mp4' => 'video/mp4', 'webm' => 'video/webm', 'ogv' => 'video/ogg', 'm4v' => 'video/mp4'];
                    if (isset($mimeTypes[$ext])) {
                        $img->setAttribute('type', $mimeTypes[$ext]);
                    }
                }

                // Show the first frame as a poster: load just enough of the video
                // to render it, and nudge the start time past 0 so browsers that
                // otherwise show a blank frame (notably iOS Safari) paint it.
                if (!$img->getAttribute('poster')) {
                    $img->setAttribute('preload', 'metadata');
                    if ($src && !str_contains($src, '#')) {
                        $img->setAttribute('src', $src . '#t=0.001');
                    }
                }
            }
            $widthAttr = $img?->attributes->getNamedItem("width");
            $heightAttr = $img?->attributes->getNamedItem("height");
            if ($widthAttr && $heightAttr && (float) $heightAttr->nodeValue > 0) {
                $ratio = (float) $widthAttr->nodeValue / (float) $heightAttr->nodeValue;
                $node->setAttribute("style", "flex: {$ratio};");
            }

            if (!$wrapperNode) {
                $wrapperNode = $dom->getDoc()->createElement("div");
                $wrapperNode->setAttribute("class", "gallery");
                $parent->insertBefore($wrapperNode, $node);
            }

            $wrapperNode->appendChild($node);
        }

        return $dom->getHtml();
    }
}
