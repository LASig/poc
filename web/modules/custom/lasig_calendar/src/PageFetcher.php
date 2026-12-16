<?php

declare(strict_types=1);

namespace Drupal\lasig_calendar;

use Drupal\lasig_event\InputCleaner;
use GuzzleHttp\ClientInterface;

/**
 * Fetches a public web page and turns it into text plus a list of links.
 *
 * Guards, since the address comes from a form:
 * - only http and https;
 * - the host must resolve only to public addresses (no localhost, private or
 *   reserved ranges), checked again on every redirect;
 * - at most 5 redirects, 15 seconds and 2 MB per page;
 * - HTML or plain text only.
 */
class PageFetcher {

  /**
   * Most bytes read from a page.
   */
  private const MAX_BYTES = 2 * 1024 * 1024;

  /**
   * Most characters of page text kept for the AI.
   */
  private const MAX_TEXT = 20000;

  /**
   * Most links kept for the AI.
   */
  private const MAX_LINKS = 120;

  public function __construct(
    protected ClientInterface $httpClient,
  ) {}

  /**
   * Fetches a page.
   *
   * @return array
   *   'url' (final address after redirects), 'title', 'text', and 'links':
   *   a numbered list of ['text' => ..., 'url' => ...].
   *
   * @throws \RuntimeException
   *   When the address is not allowed or the page cannot be read.
   */
  public function fetch(string $url): array {
    $url = trim($url);
    for ($redirects = 0; $redirects <= 5; $redirects++) {
      $this->assertAllowed($url);
      $response = $this->httpClient->request('GET', $url, [
        'allow_redirects' => FALSE,
        'http_errors' => FALSE,
        'timeout' => 15,
        'connect_timeout' => 10,
        'headers' => [
          'User-Agent' => 'LA ACM SIGGRAPH community calendar (lasiggraph.org)',
          'Accept' => 'text/html,application/xhtml+xml;q=0.9,text/plain;q=0.8',
        ],
      ]);
      $status = $response->getStatusCode();
      if ($status >= 300 && $status < 400 && $response->hasHeader('Location')) {
        $url = $this->absolute($response->getHeaderLine('Location'), $url);
        continue;
      }
      if ($status !== 200) {
        throw new \RuntimeException("The page answered with status $status.");
      }
      $type = strtolower($response->getHeaderLine('Content-Type'));
      if ($type !== '' && !str_contains($type, 'html') && !str_contains($type, 'text/plain')) {
        throw new \RuntimeException("The address is not a web page ($type).");
      }
      $body = $response->getBody()->read(self::MAX_BYTES);
      return str_contains($type, 'text/plain')
        ? ['url' => $url, 'title' => '', 'text' => mb_substr(InputCleaner::block($body), 0, self::MAX_TEXT), 'links' => []]
        : $this->parse($body, $url);
    }
    throw new \RuntimeException('Too many redirects.');
  }

  /**
   * Refuses addresses that are not public http(s) web pages.
   */
  protected function assertAllowed(string $url): void {
    $parts = parse_url($url);
    $scheme = strtolower($parts['scheme'] ?? '');
    $host = $parts['host'] ?? '';
    if (!in_array($scheme, ['http', 'https'], TRUE) || $host === '') {
      throw new \RuntimeException('Only http and https web addresses can be used.');
    }
    $host = trim($host, '[]');
    $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : array_merge(
      gethostbynamel($host) ?: [],
      array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'),
    );
    if (!$ips) {
      throw new \RuntimeException("The site $host could not be found.");
    }
    foreach ($ips as $ip) {
      if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        throw new \RuntimeException('That address points to a private or local network and cannot be used.');
      }
    }
  }

  /**
   * Extracts the title, readable text and links from HTML.
   */
  protected function parse(string $html, string $url): array {
    $doc = new \DOMDocument();
    libxml_use_internal_errors(TRUE);
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
    libxml_clear_errors();
    $xpath = new \DOMXPath($doc);

    $title = trim((string) ($xpath->evaluate('string(//meta[@property="og:title"]/@content)') ?: $xpath->evaluate('string(//title)')));

    foreach (iterator_to_array($xpath->query('//script|//style|//noscript|//svg|//iframe|//template|//form')) as $node) {
      $node->parentNode?->removeChild($node);
    }
    // Prefer the main content; fall back to the body without its page chrome.
    $root = $xpath->query('//main')->item(0) ?? $xpath->query('//article')->item(0);
    if (!$root) {
      foreach (iterator_to_array($xpath->query('//header|//footer|//nav|//aside')) as $node) {
        $node->parentNode?->removeChild($node);
      }
      $root = $xpath->query('//body')->item(0) ?? $doc->documentElement;
    }

    $links = [];
    $seen = [];
    foreach ($xpath->query('.//a[@href]', $root) as $a) {
      $href = trim($a->getAttribute('href'));
      if ($href === '' || preg_match('/^(#|mailto:|tel:|javascript:)/i', $href)) {
        continue;
      }
      $absolute = $this->absolute($href, $url);
      $text = InputCleaner::line($a->textContent) ?: InputCleaner::line($a->getAttribute('title')) ?: '(no text)';
      if (isset($seen[$absolute]) || !preg_match('#^https?://#i', $absolute)) {
        continue;
      }
      $seen[$absolute] = TRUE;
      $links[] = ['text' => mb_substr($text, 0, 120), 'url' => $absolute];
      if (count($links) >= self::MAX_LINKS) {
        break;
      }
    }

    // Line breaks around block elements, so the text keeps its structure.
    foreach ($xpath->query('.//p|.//div|.//li|.//h1|.//h2|.//h3|.//h4|.//h5|.//h6|.//br|.//tr|.//section|.//article|.//dt|.//dd', $root) as $block) {
      $block->parentNode?->insertBefore($doc->createTextNode("\n"), $block);
      $block->appendChild($doc->createTextNode("\n"));
    }
    $text = InputCleaner::block($root?->textContent ?? '');

    return [
      'url' => $url,
      'title' => InputCleaner::line($title),
      'text' => mb_substr($text, 0, self::MAX_TEXT),
      'links' => $links,
    ];
  }

  /**
   * Resolves a link against the page it is on.
   */
  public function absolute(string $href, string $base): string {
    if (preg_match('#^https?://#i', $href)) {
      return $href;
    }
    $b = parse_url($base);
    $origin = ($b['scheme'] ?? 'https') . '://' . ($b['host'] ?? '') . (isset($b['port']) ? ':' . $b['port'] : '');
    if (str_starts_with($href, '//')) {
      return ($b['scheme'] ?? 'https') . ':' . $href;
    }
    if (str_starts_with($href, '/')) {
      return $origin . $href;
    }
    $dir = preg_replace('#/[^/]*$#', '/', $b['path'] ?? '/');
    $path = $dir . $href;
    // Collapse ./ and ../ segments.
    $segments = [];
    foreach (explode('/', $path) as $segment) {
      if ($segment === '..') {
        array_pop($segments);
      }
      elseif ($segment !== '.') {
        $segments[] = $segment;
      }
    }
    return $origin . implode('/', $segments);
  }

}
