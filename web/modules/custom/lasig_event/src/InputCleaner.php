<?php

declare(strict_types=1);

namespace Drupal\lasig_event;

use Drupal\Component\Utility\Html;

/**
 * Cleans text that editors type or paste (often from Word or email).
 *
 * Most event and presenter fields are plain-text boxes, so fonts, styles and
 * colors never arrive. The presenter bio allows bold, italics and links:
 * richBlock() keeps <p>, <br>, <strong>, <em> and <a href> and removes every
 * other tag and attribute, style, font, size and color. What can still arrive from a paste is cleaned
 * here:
 *
 * - HTML or XML tags, and Word's conditional comments;
 * - invisible characters: zero-width spaces and joiners, soft hyphens,
 *   byte-order marks, control characters;
 * - unusual spaces (non-breaking, thin, ideographic) and Unicode line or
 *   paragraph separators, which become ordinary spaces or line breaks;
 * - Word and Symbol-font bullets (•, ◦, ▪, , ...), which become "- ";
 * - runs of spaces, tabs and blank lines.
 *
 * Quotes, dashes and accented letters are kept: they are real text.
 */
final class InputCleaner {

  /**
   * Cleans a single-line value (title, name, job title, company).
   */
  public static function line(?string $text): string {
    return trim(preg_replace('/\s+/u', ' ', self::common((string) $text)));
  }

  /**
   * Cleans multi-line text (notes, bio, special thanks, agenda).
   */
  public static function block(?string $text): string {
    $text = self::common((string) $text);
    // Bullets at the start of a line become "- ".
    $text = preg_replace('/^[ \t]*[•◦▪▫●○■□►▸‣⁃∙·\x{F0B7}\x{F0A7}\x{F076}\x{F0D8}\x{F0FC}][ \t]*/mu', '- ', $text);
    // Spaces and tabs inside a line collapse; trailing spaces go.
    $text = preg_replace('/[ \t]+/u', ' ', $text);
    $text = preg_replace('/ *\n */u', "\n", $text);
    // At most one blank line between paragraphs.
    $text = preg_replace('/\n{3,}/u', "\n\n", $text);
    return trim($text);
  }

  /**
   * Steps shared by both kinds of text.
   */
  private static function common(string $text): string {
    $text = self::encoding($text);
    // Word conditional comments and any tags; paragraph and line breaks in
    // HTML (from the bio) are kept as line breaks.
    $text = preg_replace('/<!--.*?-->/su', '', $text);
    $text = preg_replace('#<br\s*/?>#i', "\n", $text);
    $text = preg_replace('#</p\s*>#i', "\n\n", $text);
    $text = strip_tags($text);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    // Line endings and Unicode line/paragraph separators.
    $text = str_replace(["\r\n", "\r", "\u{2028}", "\u{0085}", "\u{000B}", "\u{000C}"], "\n", $text);
    $text = str_replace("\u{2029}", "\n\n", $text);
    return self::characters($text);
  }

  /**
   * UTF-8 and composed accents.
   */
  private static function encoding(string $text): string {
    if (!mb_check_encoding($text, 'UTF-8')) {
      $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    }
    if (class_exists(\Normalizer::class)) {
      $text = \Normalizer::normalize($text, \Normalizer::FORM_C) ?: $text;
    }
    return $text;
  }

  /**
   * Unusual spaces, invisible characters and control characters.
   */
  private static function characters(string $text): string {
    // Unusual spaces become ordinary spaces.
    $text = preg_replace('/[\x{00A0}\x{1680}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]/u', ' ', $text);
    // Invisible characters are removed.
    $text = preg_replace('/[\x{00AD}\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $text);
    // Other control characters (keep tab and newline).
    return preg_replace('/[\x{0000}-\x{0008}\x{000E}-\x{001F}\x{007F}-\x{009F}]/u', '', $text);
  }

  /**
   * Cleans formatted text that may only use bold, italics and links (the bio).
   *
   * Keeps paragraphs, line breaks, <strong>, <em> and links (<a> with an
   * http, https or mailto href, nothing else); <b> and <i> become
   * <strong> and <em>; headings, divs and list items become paragraphs; every
   * other tag is removed but its text kept; every other attribute (style,
   * class, font face, size, color, target) is removed. Plain text becomes
   * paragraphs.
   */
  public static function richBlock(?string $html): string {
    $html = self::encoding((string) $html);
    $visible = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if (trim(self::characters($visible), " \t\n\r\0\x0B") === '') {
      return '';
    }
    if (!preg_match('#<[a-z/!]#i', $html)) {
      return self::textToHtml($html);
    }
    $html = preg_replace('/<!--.*?-->/su', '', $html);
    $dom = Html::load($html);
    $body = $dom->getElementsByTagName('body')->item(0);
    self::cleanChildren($body, $dom);
    self::wrapLooseText($body, $dom);
    $out = Html::serialize($dom);
    // Empty paragraphs and leading or trailing breaks inside paragraphs.
    $out = preg_replace('#<p>(\s|&nbsp;|<br\s*/?>)*</p>#u', '', $out);
    $out = preg_replace('#<p>(\s|<br\s*/?>)+#u', '<p>', $out);
    $out = preg_replace('#(\s|<br\s*/?>)+</p>#u', '</p>', $out);
    return trim(preg_replace('#</p>\s*<p>#', "</p>\n<p>", $out));
  }

  /**
   * Turns plain text into paragraphs: blank lines separate paragraphs.
   */
  public static function textToHtml(?string $text): string {
    $text = self::block($text);
    if ($text === '') {
      return '';
    }
    $paragraphs = preg_split('/\n{2,}/', $text);
    return implode("\n", array_map(
      fn(string $p) => '<p>' . str_replace("\n", '<br>', Html::escape($p)) . '</p>',
      $paragraphs,
    ));
  }

  /**
   * Puts text and inline elements that sit between paragraphs into one.
   */
  private static function wrapLooseText(\DOMNode $body, \DOMDocument $dom): void {
    $run = [];
    $flush = function (?\DOMNode $before) use (&$run, $body, $dom): void {
      $text = '';
      foreach ($run as $n) {
        $text .= $n->textContent;
      }
      if (trim($text) !== '') {
        $p = $dom->createElement('p');
        $body->insertBefore($p, $before);
        foreach ($run as $n) {
          $p->appendChild($n);
        }
      }
      else {
        foreach ($run as $n) {
          $body->removeChild($n);
        }
      }
      $run = [];
    };
    foreach (iterator_to_array($body->childNodes) as $child) {
      if ($child instanceof \DOMElement && strtolower($child->tagName) === 'p') {
        $flush($child);
      }
      else {
        $run[] = $child;
      }
    }
    $flush(NULL);
  }

  /**
   * Removes disallowed tags and all attributes below a node.
   */
  private static function cleanChildren(\DOMNode $node, \DOMDocument $dom): void {
    $keep = ['p', 'br', 'strong', 'em', 'a'];
    $rename = ['b' => 'strong', 'i' => 'em'];
    $blocks = ['div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'li', 'blockquote', 'section', 'article', 'pre'];
    foreach (iterator_to_array($node->childNodes) as $child) {
      if ($child instanceof \DOMText) {
        $child->nodeValue = self::characters($child->nodeValue);
        continue;
      }
      if (!$child instanceof \DOMElement) {
        $node->removeChild($child);
        continue;
      }
      $tag = strtolower($child->tagName);
      if (in_array($tag, ['script', 'style', 'head', 'title', 'meta', 'link', 'xml'], TRUE)) {
        $node->removeChild($child);
        continue;
      }
      self::cleanChildren($child, $dom);
      $new = $rename[$tag] ?? (in_array($tag, $blocks, TRUE) ? 'p' : NULL);
      // A block that already holds paragraphs is unwrapped, not nested.
      if ($new === 'p' && $child->getElementsByTagName('p')->length) {
        $new = NULL;
        $tag = 'div';
      }
      if ($new) {
        $replacement = $dom->createElement($new);
        while ($child->firstChild) {
          $replacement->appendChild($child->firstChild);
        }
        $node->replaceChild($replacement, $child);
        $child = $replacement;
        $tag = $new;
      }
      if (!in_array($tag, $keep, TRUE)) {
        while ($child->firstChild) {
          $node->insertBefore($child->firstChild, $child);
        }
        $node->removeChild($child);
        continue;
      }
      $href = $tag === 'a' ? trim($child->getAttribute('href')) : '';
      while ($child->attributes->length) {
        $child->removeAttribute($child->attributes->item(0)->name);
      }
      if ($tag === 'a') {
        if (preg_match('#^(https?://|mailto:)#i', $href)) {
          $child->setAttribute('href', $href);
        }
        else {
          // No usable address: keep the words, drop the link.
          while ($child->firstChild) {
            $node->insertBefore($child->firstChild, $child);
          }
          $node->removeChild($child);
        }
      }
    }
  }

}
