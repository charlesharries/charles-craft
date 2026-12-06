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
                $this->prepareVideo($img);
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

    /**
     * Attributes web/js/video.js relies on. They must be in the HTML rather than
     * added by script: iOS Safari decides whether a video can play inline (and
     * autoplay) when the page is parsed.
     */
    private function prepareVideo(\DOMElement $video): void
    {
        $src = $video->getAttribute('src');

        // Autoplay is what makes iOS Safari fetch and show the first frame, and
        // it only starts muted inline videos once they're on screen. video.js
        // handles pausing and resuming as they scroll in and out of view.
        $video->setAttribute('autoplay', '');
        $video->setAttribute('playsinline', '');
        $video->setAttribute('muted', '');

        // Safari won't load the file without a type.
        $mimeTypes = ['mov' => 'video/quicktime', 'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'webm' => 'video/webm', 'ogv' => 'video/ogg'];
        $ext = strtolower(pathinfo(parse_url($src, PHP_URL_PATH) ?? '', PATHINFO_EXTENSION));
        if (!$video->getAttribute('type') && isset($mimeTypes[$ext])) {
            $video->setAttribute('type', $mimeTypes[$ext]);
        }
    }
}
