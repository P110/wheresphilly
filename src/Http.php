<?php

/** Thin cURL wrapper shared by every upstream source. */
class Http
{
    const USER_AGENT = "Mozilla/5.0 (compatible; wheresphilly/2.0)";

    /**
     * @return array{status: int, body: string} status is 0 when the request never completed
     */
    public static function get(string $url, array $headers = [], array $options = []): array
    {
        $curl = self::prepare($url, $headers, $options);
        $body = curl_exec($curl);
        return self::result($curl, $body === false ? "" : $body);
    }

    /**
     * Makes several requests at once.
     * @param array<string, string> $urls
     * @return array<string, array{status: int, body: string}> under the same keys
     */
    public static function getAll(array $urls, array $headers = []): array
    {
        $multi = curl_multi_init();
        $requests = array_map(function ($url) use ($multi, $headers) {
            $curl = self::prepare($url, $headers);
            curl_multi_add_handle($multi, $curl);
            return $curl;
        }, $urls);
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running) { curl_multi_select($multi, 1); }
        } while ($running && $status === CURLM_OK);

        return array_map(function ($curl) { return self::result($curl, (string) curl_multi_getcontent($curl)); }, $requests);
    }

    private static function result($curl, string $body): array
    {
        return ["status" => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), "body" => $body];
    }

    private static function prepare(string $url, array $headers = [], array $options = [])
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, $options + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_ENCODING => "",
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        return $curl;
    }

    /** Fetches and decodes JSON, throwing on anything other than a 200 with a JSON body. */
    public static function json(string $url, array $headers = []): array
    {
        return self::decode($url, self::get($url, $headers));
    }

    public static function decode(string $url, array $response): array
    {
        $data = json_decode($response["body"], true);
        if ($response["status"] !== 200 || !is_array($data)) {
            throw new RuntimeException(parse_url($url, PHP_URL_HOST) . " returned HTTP {$response['status']}");
        }
        return $data;
    }
}
