<?php
namespace MultiPic;

/** Resolve once per hop. Never let cURL resolve a second, possibly private address. */
final class RemoteFile
{
    public static function target(string $url): array
    {
        if (strlen($url)>4096 || preg_match('/[\x00-\x20\x7f\\\\]/',$url)
            || !preg_match('~^(https?)://([a-z0-9.-]+)(?::([0-9]+))?([/?#].*)?$~iD',$url,$m)) {
            throw new \RuntimeException('Укажи прямую ссылку http:// или https://');
        }
        $scheme=strtolower($m[1]);
        $host=strtolower($m[2]);
        $port=$scheme==='https'?443:80;
        if ((isset($m[3]) && $m[3]!=='' && (int)$m[3]!==$port) || !filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)
            || !preg_match('/\.[a-z]{2,63}$/D',$host)) {
            throw new \RuntimeException('Нужен публичный домен со стандартным портом');
        }
        return [$scheme.'://'.$host,$host,$port];
    }

    public static function download(string $url,int $limit,callable $save): array
    {
        if (!function_exists('curl_init')) throw new \RuntimeException('Для загрузки по ссылке требуется PHP cURL');
        $stream=tmpfile();
        if (!$stream) throw new \RuntimeException('Не удалось создать временный файл');
        try {
            for ($hop=0;$hop<4;$hop++) {
                [,$host,$port]=self::target($url);
                $ip=gethostbyname($host);
                if (!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)
                    || preg_match('/^(?:0\.|100\.(?:6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.|169\.254\.|192\.0\.[02]\.|192\.88\.99\.|198\.(?:18|19|51\.100)\.|203\.0\.113\.|(?:22[4-9]|2[3-5]\d)\.)/',$ip)) {
                    throw new \RuntimeException('Адрес недоступен или запрещён');
                }
                rewind($stream);
                ftruncate($stream,0);
                $overflow=false;
                $ch=curl_init($url);
                curl_setopt_array($ch,[
                    CURLOPT_PROXY=>'', CURLOPT_FOLLOWLOCATION=>false, CURLOPT_RESOLVE=>["$host:$port:$ip"],
                    CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>20, CURLOPT_PROTOCOLS=>CURLPROTO_HTTP|CURLPROTO_HTTPS,
                    CURLOPT_WRITEFUNCTION=>static function($ch,$chunk) use ($stream,$limit,&$overflow) {
                        if (ftell($stream)+strlen($chunk)>$limit) { $overflow=true; return 0; }
                        return fwrite($stream,$chunk);
                    }
                ]);
                $ok=curl_exec($ch);
                $status=curl_getinfo($ch,CURLINFO_HTTP_CODE);
                $next=curl_getinfo($ch,CURLINFO_REDIRECT_URL);
                unset($ch);
                if ($overflow) throw new \RuntimeException('Превышен размер файла',1003);
                if (!$ok) break;
                if ($status===200) {
                    fflush($stream);
                    return $save(stream_get_meta_data($stream)['uri'],rawurldecode(preg_replace('~^.*/~s','',(string)parse_url($url,PHP_URL_PATH))) ?: 'file');
                }
                if (!$next || !in_array($status,[301,302,303,307,308],true)) break;
                $url=$next;
            }
            throw new \RuntimeException('Не удалось скачать файл. Проверь прямую ссылку.');
        } finally { fclose($stream); }
    }
}
