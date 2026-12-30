<?php
namespace MultiPic;

final class SingleFile
{
    private const TYPES=[
        'image/jpeg'=>'jpg','image/png'=>'png','image/gif'=>'gif','image/webp'=>'webp',
        'image/avif'=>'avif','image/bmp'=>'bmp','image/x-ms-bmp'=>'bmp','image/tiff'=>'tif',
        'image/heic'=>'heic','image/heif'=>'heif','image/vnd.microsoft.icon'=>'ico','image/x-icon'=>'ico',
        'video/mp4'=>'mp4','video/webm'=>'webm','video/quicktime'=>'mov','video/x-msvideo'=>'avi',
        'video/x-matroska'=>'mkv','video/ogg'=>'ogv','video/mpeg'=>'mpeg','video/3gpp'=>'3gp',
        'audio/mpeg'=>'mp3','audio/ogg'=>'ogg','audio/x-wav'=>'wav','audio/mp4'=>'m4a',
        'application/pdf'=>'pdf','application/zip'=>'zip','application/x-7z-compressed'=>'7z',
        'application/x-rar'=>'rar','application/vnd.rar'=>'rar','text/plain'=>'txt','text/csv'=>'csv',
        'application/msword'=>'doc','application/vnd.ms-excel'=>'xls','application/vnd.ms-powerpoint'=>'ppt',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document'=>'docx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'=>'xlsx',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation'=>'pptx',
        'application/vnd.oasis.opendocument.text'=>'odt','application/vnd.oasis.opendocument.spreadsheet'=>'ods'
    ];
    private $service;
    private $cfg;
    private $table;

    public function __construct(Service $service,array $cfg,string $prefix)
    {
        $this->service=$service;
        $this->cfg=$cfg;
        $this->table=$prefix.'multipic_single';
    }

    public static function extensions(array $cfg): array
    {
        $types=array_unique(array_merge(array_values(self::TYPES),['jpeg','tiff','svg']));
        if (!empty($cfg['allowJs'])) $types[]='js';
        if (!empty($cfg['allowCss'])) $types=array_merge($types,['css','scss']);
        foreach (['upload_types','allowed_types','tv_types'] as $key) {
            $list=preg_split('/[\s,]+/',strtolower($cfg[$key] ?? ''),-1,PREG_SPLIT_NO_EMPTY);
            if ($list) $types=array_intersect($types,$list);
        }
        return array_values($types);
    }

    public static function group(string $extension): string
    {
        $ext=strtolower($extension);
        foreach ([
            'img'=>['jpg','jpeg','png','gif','webp','avif','bmp','tif','tiff','heic','heif','ico'],
            'video'=>['mp4','webm','mov','avi','mkv','ogv','mpeg','3gp'],
            'audio'=>['mp3','ogg','wav','m4a'],
            'archives'=>['zip','7z','rar'],
            'svg'=>['svg'], 'js'=>['js'], 'css'=>['css','scss'],
        ] as $group=>$extensions) {
            if (in_array($ext,$extensions,true)) return $group;
        }
        return 'docs';
    }

    // Reject active SVG rather than rewriting the user's document.
    private static function checkSvg(string $path): void
    {
        $error=new \RuntimeException('Нужен статический SVG без скриптов, внешних ссылок и встроенных стилей');
        if (!class_exists(\DOMDocument::class)) throw new \RuntimeException('Для SVG требуется PHP DOM');
        $xml=file_get_contents($path);
        if (!$xml || strpos($xml,"\0")!==false || !preg_match('//u',$xml)
            || preg_match('~<!DOCTYPE|<!ENTITY|<\?(?!xml\s)|<\?xml\s[^>]*encoding\s*=\s*["\'](?!utf-8["\'])~i',$xml)) throw $error;
        $doc=new \DOMDocument();
        if (!@$doc->loadXML($xml,LIBXML_NONET) || $doc->doctype || $doc->documentElement->tagName!=='svg') throw $error;
        $tags=['svg','g','defs','title','desc','path','rect','circle','ellipse','line','polyline','polygon',
            'text','tspan','linearGradient','radialGradient','stop','clipPath','mask','pattern','symbol','use','marker'];
        foreach ($doc->getElementsByTagName('*') as $node) {
            if ($node->namespaceURI!=='http://www.w3.org/2000/svg' || !in_array($node->tagName,$tags,true)) throw $error;
            foreach ($node->attributes as $attr) {
                $key=strtolower($attr->localName);
                if (strpos($key,'on')===0 || in_array($key,['style','base'],true)
                    || ($key==='href' && !preg_match('/^#[a-z0-9_.:-]+$/iD',$attr->value))
                    || strpos($attr->value,'\\')!==false || strpos($attr->value,'/*')!==false
                    || preg_match('~url\s*\((?!#[a-z0-9_.:-]+\))~i',$attr->value)) throw $error;
            }
        }
    }

    private function extension(string $path,string $name): string
    {
        if (!is_file($path) || !filesize($path)) throw new \RuntimeException('Файл пуст или недоступен');
        if (filesize($path)>$this->cfg['max_bytes']) throw new \RuntimeException('Превышен размер файла',1003);
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($path);
        $ext=self::TYPES[$mime] ?? '';
        $given=strtolower(pathinfo($name,PATHINFO_EXTENSION));
        if ($given==='svg' && in_array($mime,['image/svg+xml','application/xml','text/xml','text/plain'],true)) {
            self::checkSvg($path);
            $ext='svg';
        }
        if (in_array($given,['js','css','scss'],true)) {
            $mimes=$given==='js' ? ['text/javascript','application/javascript'] : ['text/css','text/x-scss'];
            if ($mime==='text/plain' || in_array($mime,$mimes,true)) $ext=$given;
        }
        if ($ext==='txt' && $given==='csv') $ext='csv';
        if (!$ext || ($ext==='txt' && $given!=='txt')) throw new \RuntimeException('Формат файла не поддерживается');
        if (in_array($ext,['jpg','png','gif','bmp','webp','tif','ico'],true) && !@getimagesize($path))
            throw new \RuntimeException('Повреждённое изображение');
        $allowed=self::extensions($this->cfg);
        $alias=['jpg'=>'jpeg','tif'=>'tiff'][$ext] ?? $ext;
        if ($given!=='' && (!in_array($given,[$ext,$alias],true) || !in_array($given,$allowed,true)))
            throw new \RuntimeException('Расширение запрещено или не соответствует содержимому');
        foreach ([$ext,$alias] as $candidate) {
            if (in_array($candidate,$allowed,true)) return $candidate;
        }
        throw new \RuntimeException('Формат запрещён настройками загрузки');
    }

    public function select(string $relative): array
    {
        $relative=ltrim($relative,'/');
        $path=$this->cfg['base'].$relative;
        Paths::inside($path,$this->cfg['base']);
        $ext=$this->extension($path,$relative);
        $given=strtolower(pathinfo($relative,PATHINFO_EXTENSION));
        if ((['jpeg'=>'jpg','tiff'=>'tif'][$given] ?? $given)!==(['jpeg'=>'jpg','tiff'=>'tif'][$ext] ?? $ext))
            throw new \RuntimeException('Расширение не соответствует содержимому');
        // Gallery masters may move or disappear independently of the plain TV.
        if (preg_match('/-[a-f0-9]{32}\.(jpg|png|webp)$/iD',$relative)) return $this->save($path,basename($path));
        return ['url'=>(!empty($this->cfg['relativePath'])?'':$this->cfg['base_url']).implode('/',array_map('rawurlencode',explode('/',$relative))),'bytes'=>filesize($path)];
    }

    public function save(string $path,string $name): array
    {
        $ext=$this->extension($path,$name);
        $format=$ext==='jpeg'?'jpg':$ext;
        if (in_array($format,['jpg','png','webp'],true)) {
            [$w,$h]=getimagesize($path);
            if (max($w,$h)>$this->cfg['edge']) {
                $image=$this->service->readScaled($path,$format,$this->cfg);
                $tmp=tempnam(sys_get_temp_dir(),'mp-img-');
                if (!$tmp) throw new \RuntimeException('Не удалось создать временный файл');
                try {
                    $write='image'.($format==='jpg'?'jpeg':$format);
                    if (!$write($image,$tmp,$format==='png'?6:$this->cfg['quality']) || !filesize($tmp))
                        throw new \RuntimeException('Не удалось уменьшить изображение');
                    if (filesize($tmp)>$this->cfg['max_bytes']) throw new \RuntimeException('Превышен размер файла',1003);
                    return $this->store($tmp,$name,$ext);
                } finally { unlink($tmp); }
            }
        }
        return $this->store($path,$name,$ext);
    }

    private function store(string $path,string $name,string $ext): array
    {
        $folder=$this->cfg['folder'];
        if (!empty($this->cfg['autoFolder'])) $folder.=self::group($ext).'/';
        $dir=$this->service->safeDirectory($this->cfg['base'],$folder);
        $url=(!empty($this->cfg['relativePath'])?'':$this->cfg['base_url']).$folder;
        $hash=hash_file('sha256',$path);
        $key=hash('sha256',$dir."\0".$ext."\0".$hash);
        if (!empty($this->cfg['filename'])) $key=hash('sha256',$key.Service::stem($name,'',$this->cfg));
        return $this->service->locked(function() use ($dir,$url,$key,$hash,$path,$name,$ext) {
            $saved=$this->service->query("SELECT filename FROM {$this->table} WHERE digest=?",[$key])->fetchColumn();
            if ($saved && basename($saved)===$saved && pathinfo($saved,PATHINFO_EXTENSION)===$ext
                && !is_link($dir.$saved) && is_file($dir.$saved) && hash_file('sha256',$dir.$saved)===$hash)
                return ['url'=>$url.$saved,'bytes'=>filesize($path)];
            $stem=empty($this->cfg['filename']) ? rtrim(substr(Service::slug($name,''),0,20),'-') : rtrim(substr(Service::stem($name,'',$this->cfg),0,48),'-');
            for ($i=0;$i<8;$i++) {
                $file=$stem.'-'.substr(bin2hex(random_bytes(3)),0,5).'.'.$ext;
                $out=@fopen($dir.$file,'xb');
                if (!$out) continue;
                $in=null;
                try {
                    $in=fopen($path,'rb');
                    if (!$in || stream_copy_to_stream($in,$out)!==filesize($path) || !fflush($out))
                        throw new \RuntimeException('Не удалось записать файл');
                    $this->service->query("INSERT INTO {$this->table}(digest,filename) VALUES(?,?) ON DUPLICATE KEY UPDATE filename=VALUES(filename)",[$key,$file]);
                    return ['url'=>$url.$file,'bytes'=>filesize($path)];
                } catch (\Throwable $e) {
                    @unlink($dir.$file);
                    throw $e;
                } finally { fclose($out); if (is_resource($in)) fclose($in); }
            }
            throw new \RuntimeException('Не удалось создать файл. Проверь права на папку.');
        });
    }
}
