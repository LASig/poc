<?php

declare(strict_types=1);

namespace Drupal\lasig_calendar;

/**
 * Reads a raw email (RFC 5322 / MIME) into headers and readable text.
 *
 * Handles multipart messages, quoted-printable and base64, character sets,
 * encoded header words, and messages attached to messages: list moderation
 * notices (Mailman, Google Groups and others) usually carry the held post as
 * an attached message, and its text is what matters.
 */
final class MailMessage {

  /**
   * Most text kept from one email.
   */
  const MAX_TEXT = 30000;

  /**
   * Parses a raw message.
   *
   * @return array
   *   subject, from, date, message_id, and text: the readable text of every
   *   part, the attached message's headers included.
   */
  public static function parse(string $raw): array {
    [$headers, $body] = self::split($raw);
    $text = trim(self::bodyText($headers, $body, 0));
    return [
      'subject' => self::header($headers, 'subject'),
      'from' => self::header($headers, 'from'),
      'date' => self::header($headers, 'date'),
      'message_id' => trim(self::header($headers, 'message-id'), '<> '),
      'text' => mb_substr(preg_replace("/\n{3,}/", "\n\n", $text), 0, self::MAX_TEXT),
    ];
  }

  /**
   * The text to process: the main headers, then the readable text.
   */
  public static function forIntake(array $message): string {
    $lines = array_filter([
      $message['from'] !== '' ? 'From: ' . $message['from'] : '',
      $message['date'] !== '' ? 'Date: ' . $message['date'] : '',
      $message['subject'] !== '' ? 'Subject: ' . $message['subject'] : '',
    ]);
    return implode("\n", $lines) . "\n\n" . $message['text'];
  }

  /**
   * Splits a message into headers (name => list of values) and body.
   */
  public static function split(string $raw): array {
    $raw = str_replace("\r\n", "\n", $raw);
    $at = strpos($raw, "\n\n");
    $head = $at === FALSE ? $raw : substr($raw, 0, $at);
    $body = $at === FALSE ? '' : substr($raw, $at + 2);
    // Unfold continued lines.
    $head = preg_replace("/\n[ \t]+/", ' ', $head);
    $headers = [];
    foreach (explode("\n", $head) as $line) {
      if (str_contains($line, ':')) {
        [$name, $value] = explode(':', $line, 2);
        $headers[strtolower(trim($name))][] = trim($value);
      }
    }
    return [$headers, $body];
  }

  /**
   * One decoded header value, or ''.
   */
  public static function header(array $headers, string $name): string {
    $value = $headers[strtolower($name)][0] ?? '';
    return $value === '' ? '' : self::decodeWords($value);
  }

  /**
   * Decodes =?charset?B/Q?...?= words in a header.
   */
  public static function decodeWords(string $value): string {
    // Spaces between two encoded words are not part of the text.
    $value = preg_replace('/(=\?[^?]+\?[BbQq]\?[^?]*\?=)\s+(?==\?)/', '$1', $value);
    return preg_replace_callback('/=\?([^?]+)\?([BbQq])\?([^?]*)\?=/', function (array $m) {
      $bytes = strtoupper($m[2]) === 'B'
        ? (string) base64_decode($m[3])
        : quoted_printable_decode(str_replace('_', ' ', $m[3]));
      return self::toUtf8($bytes, $m[1]);
    }, $value);
  }

  /**
   * The readable text of a body, by its content type.
   */
  protected static function bodyText(array $headers, string $body, int $depth): string {
    if ($depth > 5) {
      return '';
    }
    $type = self::contentType($headers);
    $mime = $type['type'];
    $body = self::decodeTransfer($body, strtolower(self::header($headers, 'content-transfer-encoding')));

    if (str_starts_with($mime, 'multipart/') && !empty($type['params']['boundary'])) {
      $parts = self::parts($body, $type['params']['boundary']);
      // multipart/alternative: one version is enough; prefer plain text.
      if ($mime === 'multipart/alternative') {
        $chosen = NULL;
        foreach ($parts as [$h, $b]) {
          $t = self::contentType($h)['type'];
          if ($t === 'text/plain' || ($chosen === NULL && ($t === 'text/html' || str_starts_with($t, 'multipart/')))) {
            $chosen = [$h, $b];
          }
        }
        return $chosen ? self::bodyText($chosen[0], $chosen[1], $depth + 1) : '';
      }
      $texts = [];
      foreach ($parts as [$h, $b]) {
        $texts[] = self::bodyText($h, $b, $depth + 1);
      }
      return implode("\n\n", array_filter(array_map('trim', $texts)));
    }
    if ($mime === 'message/rfc822') {
      [$inner_headers, $inner_body] = self::split($body);
      $intro = array_filter([
        '--- Attached message ---',
        ($v = self::header($inner_headers, 'from')) !== '' ? 'From: ' . $v : '',
        ($v = self::header($inner_headers, 'date')) !== '' ? 'Date: ' . $v : '',
        ($v = self::header($inner_headers, 'subject')) !== '' ? 'Subject: ' . $v : '',
      ]);
      return implode("\n", $intro) . "\n\n" . self::bodyText($inner_headers, $inner_body, $depth + 1);
    }
    // Attachments other than messages (images, PDFs, calendars) are skipped.
    $disposition = strtolower(self::header($headers, 'content-disposition'));
    if (str_starts_with($disposition, 'attachment') && !str_starts_with($mime, 'text/')) {
      return '';
    }
    $text = self::toUtf8($body, $type['params']['charset'] ?? 'UTF-8');
    if ($mime === 'text/html') {
      return self::htmlToText($text);
    }
    if ($mime === 'text/plain' || $mime === '') {
      return $text;
    }
    return '';
  }

  /**
   * The parts of a multipart body, each [headers, body].
   */
  protected static function parts(string $body, string $boundary): array {
    $parts = [];
    $quoted = preg_quote($boundary, '/');
    $chunks = preg_split('/^--' . $quoted . '(?:--)?[ \t]*$/m', $body);
    // The first chunk is the preamble. With a closing line, the last chunk is
    // what follows it; without one (a cut-off message), it is the last part.
    $closed = (bool) preg_match('/^--' . $quoted . '--[ \t]*$/m', $body);
    foreach (array_slice($chunks, 1, $closed ? -1 : NULL) as $chunk) {
      $parts[] = self::split(ltrim($chunk, "\n"));
    }
    return $parts;
  }

  /**
   * Content type and parameters; text/plain when absent.
   */
  protected static function contentType(array $headers): array {
    $value = $headers['content-type'][0] ?? 'text/plain';
    $pieces = explode(';', $value);
    $params = [];
    foreach (array_slice($pieces, 1) as $piece) {
      if (str_contains($piece, '=')) {
        [$k, $v] = explode('=', $piece, 2);
        $params[strtolower(trim($k))] = trim(trim($v), '"');
      }
    }
    return ['type' => strtolower(trim($pieces[0])), 'params' => $params];
  }

  /**
   * Undoes base64 or quoted-printable.
   */
  protected static function decodeTransfer(string $body, string $encoding): string {
    return match ($encoding) {
      'base64' => (string) base64_decode(preg_replace('/\s+/', '', $body)),
      'quoted-printable' => quoted_printable_decode($body),
      default => $body,
    };
  }

  /**
   * Converts text in a character set to UTF-8.
   */
  protected static function toUtf8(string $text, string $charset): string {
    $charset = strtoupper(trim($charset, '"\' '));
    if ($charset === '' || $charset === 'UTF-8' || $charset === 'US-ASCII') {
      return mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    }
    if (in_array($charset, ['ISO-8859-1', 'LATIN1'], TRUE)) {
      $charset = 'Windows-1252';
    }
    try {
      $converted = @mb_convert_encoding($text, 'UTF-8', $charset);
      return is_string($converted) ? $converted : $text;
    }
    catch (\ValueError) {
      return mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    }
  }

  /**
   * HTML to plain text, keeping links visible.
   */
  protected static function htmlToText(string $html): string {
    $html = preg_replace(['#<(script|style|head)\b[^>]*>.*?</\1\s*>#is', '#<!--.*?-->#s'], '', $html);
    $html = preg_replace_callback('#<a\b[^>]*href\s*=\s*["\']([^"\']+)["\'][^>]*>(.*?)</a>#is', function (array $m) {
      $label = trim(strip_tags($m[2]));
      return str_starts_with($m[1], 'http') && $label !== $m[1] ? "$label ($m[1])" : $label;
    }, $html);
    $html = preg_replace('#<br\s*/?>#i', "\n", $html);
    $html = preg_replace('#</(p|div|li|tr|h[1-6]|table)>#i', "\n", $html);
    $html = preg_replace('#<li[^>]*>#i', '- ', $html);
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace("/[ \t\x{00A0}]+/u", ' ', $text);
    return trim(preg_replace("/ *\n */", "\n", $text));
  }

}
