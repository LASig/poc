<?php

declare(strict_types=1);

namespace Drupal\lasig_event;

/**
 * Cleans text that editors type or paste (often from Word or email).
 *
 * The event and presenter fields are plain-text boxes, so fonts, styles and
 * colors never arrive. What can still arrive from a paste is cleaned here:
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
    if (!mb_check_encoding($text, 'UTF-8')) {
      $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    }
    if (class_exists(\Normalizer::class)) {
      $text = \Normalizer::normalize($text, \Normalizer::FORM_C) ?: $text;
    }
    // Word conditional comments and any tags.
    $text = preg_replace('/<!--.*?-->/su', '', $text);
    $text = strip_tags($text);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    // Line endings and Unicode line/paragraph separators.
    $text = str_replace(["\r\n", "\r", "\u{2028}", "\u{0085}", "\u{000B}", "\u{000C}"], "\n", $text);
    $text = str_replace("\u{2029}", "\n\n", $text);
    // Unusual spaces become ordinary spaces.
    $text = preg_replace('/[\x{00A0}\x{1680}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]/u', ' ', $text);
    // Invisible characters are removed.
    $text = preg_replace('/[\x{00AD}\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $text);
    // Other control characters (keep tab and newline).
    return preg_replace('/[\x{0000}-\x{0008}\x{000E}-\x{001F}\x{007F}-\x{009F}]/u', '', $text);
  }

}
