<?php
/**
 * Loads a page's main image eagerly, for a faster Largest Contentful Paint.
 *
 * MediaWiki lazy-loads every image and wikitext has no way to opt one out. The
 * main image is the first one marked [[File:Foo.png|class=pageimage]], the
 * class PageImages also uses to pick a page's image. Infoboxes set it.
 *
 * Both parsers put that class on the wrapper around the image, next to a typeof.
 * Matching both skips the class on any other element, such as a <div>.
 */

use Wikimedia\Parsoid\Utils\DOMCompat;

$wgHooks['OutputTransformFirstStage'][] = static function ( $parserOutput ) {
    $content = $parserOutput->getContentHolder();

    if ( $content->isParsoidContent() ) {
        $body = $content->getAsDom();
        $img = $body ? DOMCompat::querySelector( $body, '.pageimage[typeof*="mw:File"] img.mw-file-element' ) : null;
        if ( $img ) {
            $img->removeAttribute( 'loading' );
            $img->setAttribute( 'fetchpriority', 'high' );
        }
        return;
    }

    // Legacy output is a string, and building a DOM from it on every view is slow.
    $html = $content->getAsHtmlString() ?? '';
    if ( !str_contains( $html, 'pageimage' ) ) {
        return;
    }
    $newHtml = preg_replace(
        // Stops at the end of the wrapper, so a missing file doesn't match a later image.
        '~<(?:span|figure) class="(?:[^"]* )?pageimage(?: [^"]*)?" typeof="mw:File[^>]*>(?:(?!<img |</span>|</figure>).)*+<img \K([^>]*?)loading="lazy"~s',
        '$1fetchpriority="high"',
        $html,
        1,
        $count
    );
    if ( $count ) {
        $content->setAsHtmlString( $content::BODY_FRAGMENT, $newHtml );
    }
};
