<?php

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/** Downloads Philip's roster workbook and turns its rows into duties. */
class Roster
{
    // Column positions in the "Main" sheet
    const SECTOR_COUNT = 0, DATE = 1, START = 2, ORIGIN = 3, ORIGIN_CODE = 4, DESTINATION = 5, DESTINATION_CODE = 6;
    const OUTBOUND = 7, AIRCRAFT = 8, NOTES = 9, INBOUND = 10;

    public static function download(string $link): string
    {
        // OneDrive hands out an anonymous session cookie part-way through its redirects. Without a
        // cookie engine it bounces to the Microsoft login page. It also refuses non-browser agents.
        $response = Http::get($link, ["Accept-Language: en"], [
            CURLOPT_COOKIEFILE => "",
            CURLOPT_USERAGENT => "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/135.0.0.0 Safari/537.36",
        ]);
        if ($response["status"] !== 200 || substr($response["body"], 0, 2) !== "PK") {
            throw new RuntimeException("OneDrive did not return a spreadsheet (HTTP {$response['status']})");
        }
        return $response["body"];
    }

    /** @return array[] the raw rows of the main sheet */
    public static function rows(string $workbook): array
    {
        $file = tempnam(sys_get_temp_dir(), "roster");
        try {
            file_put_contents($file, $workbook);
            $reader = IOFactory::createReader("Xlsx");
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($file);
            $sheet = $spreadsheet->getSheetByName("Main") ?? $spreadsheet->getActiveSheet();
            return $sheet->toArray(null, true, false, false);
        } finally {
            @unlink($file);
        }
    }

    /**
     * @param array[] $rows
     * @return array{days: array<string, array[]>, last_seen: ?array} duties from yesterday onwards,
     *         keyed by date, plus the airport his most recent earlier flight finished at, and
     *         "logbook": how often he'd flown each route and aircraft before today
     */
    public static function parse(array $rows, string $today): array
    {
        $from = date("Y-m-d", strtotime("$today -1 day"));
        $days = [];
        $past = null;
        $logbook = ["sectors" => 0, "airports" => [], "routes" => [], "aircraft" => []];

        // The sheet is newest first, so walk it backwards to get duties in the order they're flown
        foreach (array_reverse($rows) as $row) {
            $row = array_map(function ($cell) { return is_string($cell) ? trim($cell) : $cell; }, $row);
            $date = self::date($row[self::DATE] ?? null);
            if ($date === null) { continue; }

            $duties = self::duties($row, $date);
            if ($date < $today) {
                foreach ($duties as $duty) {
                    if ($duty["kind"] === "flight") { self::log($logbook, $duty, $row[self::AIRCRAFT] ?? ""); }
                }
                // Philip keeps his own running total, which leaves out sectors he didn't fly
                if ($duties && is_numeric($row[self::SECTOR_COUNT] ?? null)) {
                    $logbook["sectors"] = max($logbook["sectors"], (int) $row[self::SECTOR_COUNT]);
                }
                foreach ($duties as $duty) {
                    if ($duty["kind"] === "flight" && ($past === null || $date >= $past["date"])) {
                        $past = ["date" => $date, "airport" => $duty["destination"]];
                    }
                }
            }
            if ($date >= $from) {
                $days[$date] = array_merge($days[$date] ?? [], $duties);
            }
        }
        ksort($days);

        $logbook["airports"] = count($logbook["airports"]);
        return ["days" => $days, "last_seen" => $past["airport"] ?? null, "logbook" => $logbook];
    }

    private static function log(array &$logbook, array $duty, $aircraft): void
    {
        foreach (array_filter([$duty["origin"]["code"], $duty["destination"]["code"]]) as $code) { $logbook["airports"][$code] = true; }
        $route = self::routeKey($duty);
        $logbook["routes"][$route] = ($logbook["routes"][$route] ?? 0) + 1;
        $aircraft = strtoupper((string) $aircraft);
        if ($aircraft !== "") { $logbook["aircraft"][$aircraft] = ($logbook["aircraft"][$aircraft] ?? 0) + 1; }
    }

    public static function routeKey(array $duty): string
    {
        return $duty["origin"]["code"] . "-" . $duty["destination"]["code"];
    }

    /** One row is a standby, some other duty, a single sector, or an out-and-back pair. */
    private static function duties(array $row, string $date): array
    {
        $origin = self::airport($row[self::ORIGIN] ?? "", $row[self::ORIGIN_CODE] ?? "");
        $destination = self::airport($row[self::DESTINATION] ?? "", $row[self::DESTINATION_CODE] ?? "");
        $start = self::time($row[self::START] ?? null);
        $outbound = self::flightCode($row[self::OUTBOUND] ?? "");
        $inbound = self::flightCode($row[self::INBOUND] ?? "");

        if ($outbound === null) {
            $label = trim(($row[self::DESTINATION] ?? "") . " " . ($row[self::DESTINATION_CODE] ?? ""));
            $label = trim($label . " " . ($row[self::OUTBOUND] ?? ""));
            if ($label === "") { return []; }

            $standby = stripos($label, "standby") !== false;
            $range = self::timeRange((string) ($row[self::NOTES] ?? ""));
            return [[
                "kind" => $standby ? "standby" : "other",
                "date" => $date,
                "label" => ucfirst($label),
                "origin" => $origin,
                "start" => $range[0] ?? $start,
                "end" => $range[1] ?? null,
            ]];
        }

        $sector = function ($code, $from, $to, $start) use ($date) {
            return [
                "kind" => "flight",
                "key" => "$date:$code:{$from['code']}",
                "date" => $date,
                "code" => $code,
                "origin" => $from,
                "destination" => $to,
                "start" => $start,
            ];
        };

        $duties = [$sector($outbound, $origin, $destination, $start)];
        if ($inbound !== null) {
            $duties[] = $sector($inbound, $destination, $origin, null);
        }
        return $duties;
    }

    private static function airport($name, $code): array
    {
        return ["code" => strtoupper((string) $code), "name" => (string) $name];
    }

    private static function flightCode($value): ?string
    {
        $value = strtoupper(str_replace(" ", "", (string) $value));
        if (preg_match("/^\d{1,5}$/", $value)) { return "EZY$value"; }
        return preg_match("/^E(ZY|JU|ZS)\w+$/", $value) ? $value : null;
    }

    private static function date($value): ?string
    {
        if (is_numeric($value) && $value > 40000) {
            return ExcelDate::excelToDateTimeObject((float) $value)->format("Y-m-d");
        }
        return null;
    }

    private static function time($value): ?string
    {
        if (is_numeric($value)) {
            $minutes = (int) round(fmod((float) $value, 1) * 1440);
            return sprintf("%02d:%02d", intdiv($minutes, 60), $minutes % 60);
        }
        return preg_match("/^(\d{1,2}):?(\d{2})$/", (string) $value, $m) ? sprintf("%02d:%s", $m[1], $m[2]) : null;
    }

    /** Standby hours are typed by hand, e.g. "12:15-20:15" or "0615-14:15". */
    private static function timeRange(string $value): ?array
    {
        if (!preg_match("/(\d{1,2}):?(\d{2})\s*[-–]\s*(\d{1,2}):?(\d{2})/u", $value, $m)) { return null; }
        return [sprintf("%02d:%s", $m[1], $m[2]), sprintf("%02d:%s", $m[3], $m[4])];
    }
}
