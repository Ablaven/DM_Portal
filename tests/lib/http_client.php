<?php

declare(strict_types=1);

class TestHttpClient
{
    private string $baseUrl;
    /** @var array<string, string> */
    private array $cookies = [];
    public string $csrfToken = '';

    public function __construct(string $baseUrl)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    /**
     * @param array<string, string|int> $headers
     * @param array<string, mixed>|string|null $body
     * @return array{status:int, headers:array<string,string>, body:string, json:array<string,mixed>|null}
     */
    public function request(string $method, string $path, $body = null, array $headers = [], bool $followRedirects = false): array
    {
        $url = str_starts_with($path, 'http') ? $path : $this->baseUrl . '/' . ltrim($path, '/');
        $hdrs = [];
        foreach ($headers as $k => $v) {
            $hdrs[$k] = (string)$v;
        }
        if ($this->cookies) {
            $pairs = [];
            foreach ($this->cookies as $ck => $cv) {
                $pairs[] = $ck . '=' . $cv;
            }
            $hdrs['Cookie'] = implode('; ', $pairs);
        }
        if ($this->csrfToken !== '' && strtoupper($method) !== 'GET' && !isset($hdrs['X-CSRF-Token'])) {
            $hdrs['X-CSRF-Token'] = $this->csrfToken;
        }

        $content = '';
        if (is_array($body)) {
            $content = http_build_query($body);
            if (!isset($hdrs['Content-Type'])) {
                $hdrs['Content-Type'] = 'application/x-www-form-urlencoded';
            }
        } elseif (is_string($body)) {
            $content = $body;
        }

        return $this->sendRaw($method, $url, $hdrs, $content, $followRedirects);
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, string|int> $headers
     * @return array{status:int, headers:array<string,string>, set_cookies:list<string>, body:string, json:array<string,mixed>|null}
     */
    public function uploadFile(string $path, string $fieldName, string $filename, string $mime, string $bytes, array $fields = [], array $headers = []): array
    {
        $url = str_starts_with($path, 'http') ? $path : $this->baseUrl . '/' . ltrim($path, '/');
        $hdrs = [];
        foreach ($headers as $k => $v) {
            $hdrs[$k] = (string)$v;
        }
        if ($this->cookies) {
            $pairs = [];
            foreach ($this->cookies as $ck => $cv) {
                $pairs[] = $ck . '=' . $cv;
            }
            $hdrs['Cookie'] = implode('; ', $pairs);
        }
        if ($this->csrfToken !== '' && !isset($hdrs['X-CSRF-Token'])) {
            $hdrs['X-CSRF-Token'] = $this->csrfToken;
        }

        $boundary = '----PlatformTestBoundary' . bin2hex(random_bytes(8));
        $hdrs['Content-Type'] = 'multipart/form-data; boundary=' . $boundary;

        $body = '';
        foreach ($fields as $fk => $fv) {
            $body .= "--{$boundary}\r\n";
            $body .= 'Content-Disposition: form-data; name="' . str_replace('"', '\\"', (string)$fk) . "\"\r\n\r\n";
            $body .= (string)$fv . "\r\n";
        }
        $body .= "--{$boundary}\r\n";
        $body .= 'Content-Disposition: form-data; name="' . str_replace('"', '\\"', $fieldName) . '"; filename="' . $filename . "\"\r\n";
        $body .= "Content-Type: {$mime}\r\n\r\n";
        $body .= $bytes . "\r\n";
        $body .= "--{$boundary}--\r\n";

        return $this->sendRaw('POST', $url, $hdrs, $body, false);
    }

    /**
     * @param array<string, string> $hdrs
     * @return array{status:int, headers:array<string,string>, set_cookies:list<string>, body:string, json:array<string,mixed>|null}
     */
    private function sendRaw(string $method, string $url, array $hdrs, string $content, bool $followRedirects): array
    {
        $hdrs['Connection'] = 'close';
        $headerLines = [];
        foreach ($hdrs as $k => $v) {
            $headerLines[] = "{$k}: {$v}";
        }

        $opts = [
            'http' => [
                'method' => strtoupper($method),
                'header' => implode("\r\n", $headerLines),
                'content' => $content,
                'ignore_errors' => true,
                'follow_location' => $followRedirects ? 1 : 0,
                'max_redirects' => $followRedirects ? 5 : 0,
                'timeout' => 15,
            ],
        ];

        $ctx = stream_context_create($opts);
        $raw = @file_get_contents($url, false, $ctx);
        $raw = $raw === false ? '' : $raw;

        $respHeaders = $http_response_header ?? [];
        $status = 0;
        $parsedHeaders = [];
        $setCookies = [];
        foreach ($respHeaders as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) {
                $status = (int)$m[1];
                $parsedHeaders = [];
                $setCookies = [];
                continue;
            }
            $pos = strpos($h, ':');
            if ($pos !== false) {
                $name = strtolower(trim(substr($h, 0, $pos)));
                $val = trim(substr($h, $pos + 1));
                if ($name === 'set-cookie') {
                    $setCookies[] = $val;
                    $semi = strpos($val, ';');
                    $kv = $semi === false ? $val : substr($val, 0, $semi);
                    $eq = strpos($kv, '=');
                    if ($eq !== false) {
                        $ck = trim(substr($kv, 0, $eq));
                        $cv = trim(substr($kv, $eq + 1));
                        if ($cv === 'deleted' || $cv === '') {
                            unset($this->cookies[$ck]);
                        } else {
                            $this->cookies[$ck] = $cv;
                        }
                    }
                }
                $parsedHeaders[$name] = $val;
            }
        }

        if (preg_match('/<meta\s+name=["\']csrf-token["\']\s+content=["\']([^"\']*)["\']/i', $raw, $cm)) {
            $this->csrfToken = html_entity_decode($cm[1], ENT_QUOTES, 'UTF-8');
        }

        $json = json_decode($raw, true);
        if (!is_array($json)) {
            $json = null;
        }

        return [
            'status' => $status,
            'headers' => $parsedHeaders,
            'set_cookies' => $setCookies,
            'body' => $raw,
            'json' => $json,
        ];
    }

    public function get(string $path, array $headers = [], bool $followRedirects = false): array
    {
        return $this->request('GET', $path, null, $headers, $followRedirects);
    }

    public function post(string $path, $body = [], array $headers = [], bool $followRedirects = false): array
    {
        return $this->request('POST', $path, $body, $headers, $followRedirects);
    }

    public function clearCookies(): void
    {
        $this->cookies = [];
        $this->csrfToken = '';
    }
}
