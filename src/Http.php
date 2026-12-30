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
        $body = curl_exec($curl);
        $status = $body === false ? 0 : (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

        return ["status" => $status, "body" => $body === false ? "" : $body];
    }

    /** Fetches and decodes JSON, throwing on anything other than a 200 with a JSON body. */
    public static function json(string $url, array $headers = []): array
    {
        $response = self::get($url, $headers);
        $data = json_decode($response["body"], true);
        if ($response["status"] !== 200 || !is_array($data)) {
            throw new RuntimeException(parse_url($url, PHP_URL_HOST) . " returned HTTP {$response['status']}");
        }
        return $data;
    }
}
