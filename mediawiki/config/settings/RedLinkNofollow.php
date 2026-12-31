<?php
/**
 * Adds rel="nofollow" to red links, to avoid unnecessary crawler traffic.
 *
 * Parsoid builds its own links without LinkRenderer, so each parser needs its
 * own hook.
 */

use Wikimedia\Parsoid\Utils\DOMCompat;

$wgHooks['HtmlPageLinkRendererEnd'][] = static function (
    $linkRenderer, $target, $isKnown, &$text, &$attribs, &$ret
) {
    if ( !$isKnown && preg_match( '/\bnew\b/S', $attribs['class'] ?? '' ) ) {
        $attribs['rel'] = 'nofollow';
    }
};

$wgHooks['OutputTransformFirstStage'][] = static function ( $parserOutput ) {
    $content = $parserOutput->getContentHolder();
    $body = $content->isParsoidContent() ? $content->getAsDom() : null;
    if ( !$body ) {
        return;
    }
    foreach ( DOMCompat::querySelectorAll( $body, 'a.new[rel~="mw:WikiLink"]' ) as $link ) {
        $link->setAttribute( 'rel', $link->getAttribute( 'rel' ) . ' nofollow' );
    }
};
