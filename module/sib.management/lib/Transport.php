<?php
declare(strict_types=1);
namespace Sib\Management;

interface Transport
{
    public function json(string $method, string $url, array $headers, ?array $body = null, ?array $basic = null): array;
}

interface TimedTransport extends Transport
{
    public function jsonWithin(int $milliseconds, string $method, string $url, array $headers,
        ?array $body = null, ?array $basic = null): array;
}

interface MetadataTransport extends Transport
{
    public function metadata(string $url,array $basic): string;
}

final class UpstreamError extends \RuntimeException
{
    public function __construct(public readonly string $reason,public readonly string $service)
    {
        parent::__construct(match ($reason) {
            'timeout'=>'Превышено время ожидания ответа от '.$service.'.',
            'connection'=>'Сервис '.$service.' недоступен. Повторите запрос позже.',
            'auth'=>'Ошибка авторизации '.$service.'.',
            'forbidden'=>'Недостаточно прав для обращения к '.$service.'.',
            'not_found'=>$service==='1С' ? 'Источник данных не опубликован или недоступен в 1С.' : 'Настроенная модель или маршрут AI API недоступны.',
            'quota'=>'Провайдер AI подтвердил исчерпание баланса или квоты.',
            'rate_limit'=>'Провайдер AI ограничил частоту запросов. Повторите позже.',
            'invalid_source'=>'1С отклонила параметры опубликованного источника.',
            'scope_mismatch'=>'1С вернула строки за пределами обязательного отбора. Отчёт не сформирован.',
            'configuration'=>'Не настроены адрес, авторизация или модель AI API.',
            'disabled'=>'Обращения к AI API отключены в настройках.',
            default=>$service.' вернул неподдерживаемый ответ.',
        });
    }

    public static function classify(string $method,int $status,int $errno,string $body): self
    {
        $service = $method==='GET' ? '1С' : 'AI API';
        $code = null;
        if ($method==='POST' && in_array($status,[402,429],true)) {
            $object = json_decode($body,true);
            $code = $object['error']['code'] ?? $object['error']['type'] ?? null;
        }
        return new self(match (true) {
            $errno===CURLE_OPERATION_TIMEDOUT || in_array($status,[408,504],true)=>'timeout',
            $errno!==0 || $status>=500=>'connection',
            $status===401=>'auth',
            $status===403=>'forbidden',
            $status===404=>'not_found',
            $method==='GET' && $status===400=>'invalid_source',
            $method==='POST' && ($status===402 || in_array($code,['insufficient_quota','billing_hard_limit_reached',
                'credit_balance_too_low','insufficient_balance','quota_exceeded'],true))=>'quota',
            $method==='POST' && $status===429=>'rate_limit',
            default=>'response',
        },$service);
    }
}

final class CurlTransport implements TimedTransport, MetadataTransport
{
    public function __construct(private int $timeout = 40, private int $maxBytes = 2097152) {}
    /** Preserve numeric JSON tokens exactly for OData; AI responses use ordinary JSON decoding. */
    public static function decodeOData(string $json): array
    {
        // Match whole quoted strings (including escapes) first, so numbers inside them are untouched.
        // Decimal/exponent tokens become strings before PHP's binary floating-point conversion.
        json_decode($json, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        $safe = preg_replace_callback(
            '~"(?:[^"\\\\]|\\\\.)*"(*SKIP)(*F)|-?(?:0|[1-9][0-9]*)(?:\\.[0-9]+(?:[eE][+-]?[0-9]+)?|[eE][+-]?[0-9]+)~s',
            static fn(array $m): string => '"' . $m[0] . '"',
            $json
        );
        if ($safe === null) { throw new \RuntimeException('Invalid OData JSON'); }
        $decoded = json_decode($safe, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        if (!is_array($decoded)) { throw new \RuntimeException('Invalid OData JSON'); }
        return $decoded;
    }

    public function json(string $method, string $url, array $headers, ?array $body = null, ?array $basic = null): array
    {
        return $this->jsonWithin($this->timeout*1000,$method,$url,$headers,$body,$basic);
    }

    public function jsonWithin(int $milliseconds,string $method,string $url,array $headers,?array $body=null,?array $basic=null):array
    {
        $data=$this->request($milliseconds,$method,$url,$headers,$body,$basic,$this->maxBytes);
        try {
            $decoded = $method === 'GET' ? self::decodeOData($data) : json_decode($data,true,64,JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\RuntimeException|\JsonException) {
            throw new UpstreamError('response',$method==='GET'?'1С':'AI API');
        }
        if (!is_array($decoded)) { throw new UpstreamError('response',$method==='GET'?'1С':'AI API'); }
        return $decoded;
    }

    /** Metadata is larger than a normal bounded row response. Never follow redirects. */
    public function metadata(string $url,array $basic): string
    {
        return $this->request($this->timeout*1000,'GET',$url,['Accept: application/xml'],null,$basic,20*1024*1024);
    }

    private function request(int $milliseconds,string $method,string $url,array $headers,?array $body,?array $basic,int $maxBytes): string
    {
        if (!in_array($method, ['GET','POST'], true) || ($method === 'GET' && $body !== null)) {
            throw new \InvalidArgumentException('Unsupported HTTP request');
        }
        foreach ($headers as $header) {
            if (preg_match('/[\r\n]/', $header)) { throw new \InvalidArgumentException('Invalid header'); }
        }
        if ($milliseconds<1) { throw new UpstreamError('timeout',$method==='GET'?'1С':'AI API'); }
        $timeout=min($milliseconds,$this->timeout*1000);
        $ch = curl_init($url);
        if ($ch === false) { throw new \RuntimeException('HTTP initialization failed'); }
        $data = '';
        try {
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers,
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXREDIRS => 0,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT_MS => min(8000,$timeout), CURLOPT_TIMEOUT_MS => $timeout,
                CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_WRITEFUNCTION => function ($handle, string $chunk) use (&$data,$maxBytes): int {
                    if (strlen($data) + strlen($chunk) > $maxBytes) { return 0; }
                    $data .= $chunk;
                    return strlen($chunk);
                },
            ]);
            if ($basic !== null) {
                curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
                curl_setopt($ch, CURLOPT_USERPWD, $basic[0] . ':' . $basic[1]);
            }
            if ($body !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)); }
            $ok = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($ok === false || $status < 200 || $status >= 300) {
                // Never log endpoints, credentials, server response bodies or user prompts.
                throw UpstreamError::classify($method,$status,curl_errno($ch),$data);
            }
            return $data;
        } finally { curl_close($ch); }
    }
}
