<?php
namespace MultiPic;
require_once __DIR__ . '/Gallery.php';
require_once __DIR__ . '/Compat.php';
require_once __DIR__ . '/Paths.php';
require_once __DIR__ . '/ImageMemory.php';
require_once __DIR__ . '/Storage.php';
require_once __DIR__ . '/SingleFile.php';
final class Service
{
    private $modx;
    private $db;
    private $prefix;
    private $lockDepth = 0;
    private $storageBases;
    public function __construct($modx)
    {
        $this->modx = $modx;
        // MODX 2 returns xPDOConnection here, not PDO. Use the xPDO transaction/prepare API.
        $this->db = $modx;
        $this->prefix = $modx->getOption('table_prefix') . 'multipic_';
        if (!preg_match('/^[a-zA-Z0-9_]+$/D', $this->prefix)) { throw new \RuntimeException('Некорректный префикс БД'); }
    }
    public function query(string $sql, array $args = [])
    {
        $q = $this->db->prepare($sql);
        if (!$q || !$q->execute($args)) {
            $this->log('database', ['sqlstate'=>$q ? ($q->errorInfo()[0] ?? '') : 'prepare']);
            throw new \RuntimeException('Ошибка базы MultiPic. Подробности в журнале MODX.');
        }
        return $q;
    }
    public function log(string $action, array $context=[]): void
    {
        // Callers pass IDs and error classes only, never request bodies or auth tokens.
        $this->modx->log(1,'[MultiPic '.$action.'] '.json_encode($context,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE));
    }
    public function storageBases(): array
    {
        if($this->storageBases!==null)return $this->storageBases;
        $bases=[];
        foreach($this->modx->getCollection(\MultiPic\Compat::name($this->modx,'sources.modMediaSource')) as $source) {
            if(stripos(get_class($source),'FileMediaSource')===false)continue;
            $source->initialize();$base=realpath($source->getBasePath());
            if($base)$bases[]=rtrim(str_replace('\\','/',$base),'/').'/';
        }
        return $this->storageBases=array_values(array_unique($bases));
    }
    public function install(): void
    {
        $this->query("CREATE TABLE IF NOT EXISTS {$this->prefix}single (
            digest CHAR(64) CHARACTER SET ascii PRIMARY KEY, filename VARCHAR(64) CHARACTER SET ascii NOT NULL
        ) ENGINE=InnoDB");
        $this->query("CREATE TABLE IF NOT EXISTS {$this->prefix}files (
            id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY, bucket CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, original_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            profile CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, path TEXT NOT NULL, thumb TEXT NOT NULL, url TEXT NOT NULL,
            thumb_url TEXT NOT NULL, width INT NOT NULL, height INT NOT NULL, bytes BIGINT NOT NULL,
            created INT NOT NULL, UNIQUE KEY content (bucket, original_hash, profile)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->query("CREATE TABLE IF NOT EXISTS {$this->prefix}refs (
            resource INT NOT NULL, tv INT NOT NULL, file CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            PRIMARY KEY(resource,tv,file), KEY file_idx(file)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->query("CREATE TABLE IF NOT EXISTS {$this->prefix}leases (
            token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, file CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, touched INT NOT NULL,
            PRIMARY KEY(token,file), KEY file_idx(file)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->query("CREATE TABLE IF NOT EXISTS {$this->prefix}editors (
            token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            user INT NOT NULL, auth CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            tv INT NOT NULL, resource INT NOT NULL, context VARCHAR(100) NOT NULL,
            baseline CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, touched INT NOT NULL,
            KEY touched_idx(touched)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->query("CREATE TABLE IF NOT EXISTS {$this->prefix}pending (
            id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            path TEXT NOT NULL, thumb TEXT NOT NULL, created INT NOT NULL,
            KEY created_idx(created)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->query("CREATE TABLE IF NOT EXISTS {$this->prefix}schema (version INT NOT NULL PRIMARY KEY) ENGINE=InnoDB");
        // Idempotent migration, including databases from 0.1.3 without a version table.
        $index=$this->query("SHOW INDEX FROM {$this->prefix}leases WHERE Key_name='touched_idx'")->fetchColumn();
        if(!$index)$this->query("ALTER TABLE {$this->prefix}leases ADD INDEX touched_idx(touched)");
        $this->query("INSERT IGNORE INTO {$this->prefix}schema(version) VALUES(1)");
        $columns=[
            'files'=>['source_id'=>'INT NOT NULL DEFAULT 0','storage_base'=>'TEXT NULL','storage_folder'=>'TEXT NULL','owner_resource'=>'INT NOT NULL DEFAULT 0','layout'=>'TINYINT NOT NULL DEFAULT 1'],
            'pending'=>['owner_resource'=>'INT NOT NULL DEFAULT 0','layout'=>'TINYINT NOT NULL DEFAULT 1'],
            'leases'=>['reused'=>'TINYINT NOT NULL DEFAULT 0']
        ];
        foreach($columns as $table=>$fields)foreach($fields as $column=>$definition){
            if(!$this->query("SHOW COLUMNS FROM {$this->prefix}{$table} LIKE ?",[$column])->fetchColumn())$this->query("ALTER TABLE {$this->prefix}{$table} ADD COLUMN {$column} {$definition}");
        }
        $this->query("CREATE TABLE IF NOT EXISTS {$this->prefix}moves (
            file CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            old_row MEDIUMTEXT NOT NULL,new_row MEDIUMTEXT NOT NULL,
            state VARCHAR(16) NOT NULL,created INT NOT NULL,KEY created_idx(created)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->query("INSERT IGNORE INTO {$this->prefix}schema(version) VALUES(2)");

    }
    public function storage(): Storage { return new Storage($this,$this->modx,$this->prefix); }
    public function cacheRoot(): string
    {
        $base=realpath($this->modx->getOption('cache_path',null,$this->modx->getOption('core_path').'cache/'));
        if(!$base)throw new \RuntimeException('Не найдена папка кеша MODX');
        return rtrim(str_replace('\\','/',$base),'/').'/multipic/';
    }
    public function cachePath(array $file): string
    {
        return $this->cacheRoot().'thumbs/'.max(0,(int)($file['owner_resource'] ?? 0)).'/'.$file['id'].'-240-v1.'.pathinfo($file['path'],PATHINFO_EXTENSION);
    }
    public function canUse(array $cap,string $id): bool
    {
        return (bool)$this->query("SELECT 1 FROM {$this->prefix}leases WHERE token=? AND file=?",[$cap['token'],$id])->fetchColumn()
            || (!empty($cap['resource']) && (bool)$this->query("SELECT 1 FROM {$this->prefix}refs WHERE resource=? AND file=? LIMIT 1",[(int)$cap['resource'],$id])->fetchColumn());
    }
    public function thumbnail(array $file): string
    {
        Paths::master($file,$this->storageBases());
        $target=$this->cachePath($file);Paths::inside($target,$this->cacheRoot());
        if(is_file($target))return $target;
        $key='multipic-thumb-'.substr(hash('sha256',MODX_CORE_PATH.$file['id']),0,40);
        if((int)$this->query('SELECT GET_LOCK(?,10)',[$key])->fetchColumn()!==1)throw new \RuntimeException('Миниатюра обрабатывается. Повторите запрос.');
        $temp=null;$image=null;$thumb=null;
        try{
            if(is_file($target))return $target;
            $info=@getimagesize($file['path']);$mime=$info['mime'] ?? '';
            $types=['image/jpeg'=>['imagecreatefromjpeg','imagejpeg'],'image/png'=>['imagecreatefrompng','imagepng'],'image/webp'=>['imagecreatefromwebp','imagewebp']];
            if(!$info||!isset($types[$mime]))throw new \RuntimeException('Не удалось прочитать основной файл');
            $budget=ImageMemory::limit((string)ini_get('memory_limit'));if($budget<=0)$budget=268435456;
            if(ImageMemory::estimate($info[0],$info[1],240,false)>$budget-memory_get_usage(true))throw new \RuntimeException('Недостаточно памяти для миниатюры',1001);
            [$read,$write]=$types[$mime];$image=@$read($file['path']);if(!$image)throw new \RuntimeException('Не удалось прочитать основной файл');
            $thumb=$this->resize($image,240);imagedestroy($image);$image=null;
            $cacheBase=dirname(rtrim($this->cacheRoot(),'/')).'/';
            $dir=$this->safeDirectory($cacheBase,'multipic/thumbs/'.max(0,(int)($file['owner_resource'] ?? 0)).'/');
            $temp=tempnam($dir,'.thumb-');if(!$temp)throw new \RuntimeException('Не удалось создать миниатюру');
            if(!$write($thumb,$temp,$mime==='image/png'?6:85)||!rename($temp,$target))throw new \RuntimeException('Не удалось записать миниатюру');
            $temp=null;@chmod($target,0600);return $target;
        }finally{
            foreach([$image,$thumb] as $handle)if(is_resource($handle)||is_object($handle))imagedestroy($handle);
            if($temp&&is_file($temp))@unlink($temp);
            $this->query('SELECT RELEASE_LOCK(?)',[$key]);
        }
    }
    public function import(string $input,array $cfg,string $token,string $fallback,int $resource=0): array
    {
        if (!is_file($input) || filesize($input)>$cfg['max_bytes']) throw new \RuntimeException('Превышен размер файла',1003);
        self::checkPhotoType(strtolower(pathinfo($input,PATHINFO_EXTENSION)),$cfg);
        $existing=$this->locked(function() use ($input,$cfg,$token){
            $known=$this->query("SELECT * FROM {$this->prefix}files WHERE path=? LIMIT 1",[$input])->fetch(\PDO::FETCH_ASSOC);
            if($known){Paths::master($known,[$cfg['base']]);if(!is_file($input))throw new \RuntimeException('Файл отсутствует');$this->lease($token,$known['id'],true);return $this->item($known);}
            return null;
        });
        return $existing ?? $this->upload($input,basename($input),$cfg,$token,$fallback,$resource);
    }
    // Separate rows avoid losing new gallery tokens when another manager request
    // writes an older PHP session snapshot, or an extension closes the session early.
    private function editorAuth(): string
    {
        return hash('sha256', (string)$this->modx->user->getUserToken('mgr'));
    }
    public function createEditor(int $tv, int $resource, string $context): string
    {
        $token=bin2hex(random_bytes(32));
        $this->query("INSERT INTO {$this->prefix}editors(token,user,auth,tv,resource,context,baseline,touched) VALUES(?,?,?,?,?,?,?,?)",
            [$token,(int)$this->modx->user->get('id'),$this->editorAuth(),$tv,$resource,$context,$this->fingerprint($resource),time()]);
        return $token;
    }
    public function editor(string $token): ?array
    {
        if(!preg_match('/^[a-f0-9]{64}$/D',$token))return null;
        $cap=$this->query("SELECT * FROM {$this->prefix}editors WHERE token=? AND user=? AND auth=? AND touched>=?",
            [$token,(int)$this->modx->user->get('id'),$this->editorAuth(),time()-86400])->fetch(\PDO::FETCH_ASSOC);
        return $cap ?: null;
    }
    public function touchEditor(string $token): void
    {
        $this->query("UPDATE {$this->prefix}editors SET touched=? WHERE token=? AND user=? AND auth=?",
            [time(),$token,(int)$this->modx->user->get('id'),$this->editorAuth()]);
    }
    public function savedEditor(string $token, int $resource, ?string $baseline=null): void
    {
        $this->query("UPDATE {$this->prefix}editors SET resource=?,baseline=?,touched=? WHERE token=? AND user=? AND auth=?",
            [$resource,$baseline ?? $this->fingerprint($resource),time(),$token,(int)$this->modx->user->get('id'),$this->editorAuth()]);
    }
    public function acquire(): void
    {
        if($this->lockDepth++ > 0)return;
        $key='multipic-'.substr(hash('sha256',MODX_CORE_PATH.$this->prefix),0,40);
        if((int)$this->query('SELECT GET_LOCK(?,10)',[$key])->fetchColumn()!==1){$this->lockDepth=0;throw new \RuntimeException('Хранилище занято. Повторите действие.');}
    }
    public function release(): void
    {
        if($this->lockDepth<1 || --$this->lockDepth>0)return;
        $key='multipic-'.substr(hash('sha256',MODX_CORE_PATH.$this->prefix),0,40);
        $this->query('SELECT RELEASE_LOCK(?)',[$key]);
    }
    public function locked(callable $work)
    {
        $this->acquire();
        try{return $work();}finally{$this->release();}
    }
    public function file(string $id): ?array
    {
        $r = $this->query("SELECT * FROM {$this->prefix}files WHERE id=?", [$id])->fetch(\PDO::FETCH_ASSOC);
        return $r ?: null;
    }
    public function lease(string $token, string $file, bool $reused=false): void
    {
        $this->query("INSERT INTO {$this->prefix}leases(token,file,touched,reused) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE touched=VALUES(touched),reused=GREATEST(reused,VALUES(reused))", [$token, $file, time(),(int)$reused]);
    }
    public function item(array $file): array
    {
        return ['id' => bin2hex(random_bytes(16)), 'file' => $file['id'], 'url' => $file['url'], 'thumb' => $file['thumb_url'], 'width' => (int)$file['width'], 'height' => (int)$file['height'], 'title' => '', 'alt' => '', 'active' => true];
    }
    public function config($tv, string $context, $resource=null): array
    {
        $props = $tv->get('input_properties');
        if (is_string($props)) { $props = @unserialize($props, ['allowed_classes' => false]); }
        $props = is_array($props) ? $props : [];
        $source = $tv->getSource($context);
        if (!$source) { throw new \RuntimeException('Не выбран медиаисточник TV'); }
        $source->initialize();
        $sourceProperties=$source->getPropertyList();
        if (!$source->checkPolicy('view') || !$source->checkPolicy('create')) { throw new \RuntimeException('Нет доступа к источнику'); }
        $class = get_class($source);
        if (stripos($class, 'FileMediaSource') === false) { throw new \RuntimeException('В alpha поддержан только файловый медиаисточник'); }
        $base = realpath($source->getBasePath());
        if (!$base || !is_dir($base)) { throw new \RuntimeException('Не найдена папка источника'); }
        $vars=[
            '{id}' => $resource && $resource->get('id') ? (string)(int)$resource->get('id') : 'new',
            '{parent}' => (string)($resource ? (int)$resource->get('parent') : 0),
            '{context}' => $context,
            '{alias}' => self::slug((string)($resource ? $resource->get('alias') : ''),'new'),
            '{tv}' => self::slug((string)$tv->get('name'),''),
        ];
        $folder=trim($props['folder'] ?? '') ?: $this->modx->getOption('multipic.folder',null,'multipic/');
        // Gallery storage already appends the resource ID and promotes new resources on save.
        if ($tv->get('type')==='multipic') $folder=preg_replace('~/\{id\}/?$~D','',$folder);
        $folder=Gallery::folder(strtr($folder,$vars));
        $autoFolder=(string)($props['autoFolder'] ?? '0')==='1';
        if ($autoFolder && $tv->get('type')==='multipic') $folder.='img/';
        $pattern=strtr(trim($props['filename'] ?? ''),$vars);
        if (preg_match('~[{}]~',str_replace('{name}','',$pattern)) || preg_match('~[./\\\\]~',$pattern))
            throw new \InvalidArgumentException('Проверь шаблон имени файла. Укажи имя без пути и расширения.');
        return ['source' => (int)$source->get('id'), 'base' => rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR,
            'relativePath' => (string)($props['relativePath'] ?? '0') === '1',
            'base_url' => rtrim($source->getBaseUrl(), '/') . '/',
            'upload_types' => (string)$this->modx->getOption('upload_files',null,''),
            'allowed_types' => (string)$source->getOption('allowedFileTypes',$sourceProperties,''),
            'thumbFit' => ($props['thumbFit'] ?? '') === 'contain' ? 'contain' : 'cover',
            'folder' => $folder,
            'autoFolder' => $autoFolder,
            'allowJs' => $tv->get('type')==='multipicsingle' && (string)($props['allowJs'] ?? '0')==='1',
            'allowCss' => $tv->get('type')==='multipicsingle' && (string)($props['allowCss'] ?? '0')==='1',
            'filename' => $pattern,
            'tv_types' => trim($props['extensions'] ?? ''),
            'max' => max(1, min(1000, (int)(!empty($props['maxFiles']) ? $props['maxFiles'] : $this->modx->getOption('multipic.max_files', null, 30)))),
            'edge' => 2000, 'quality' => 90,
            'max_bytes' => (int)$this->modx->getOption('upload_maxsize',null,1048576)];
    }
    public function safeDirectory(string $base, string $relative): string
    {
        $current = rtrim($base, DIRECTORY_SEPARATOR);
        foreach (explode('/', trim($relative, '/')) as $part) {
            if ($part === '' || $part === '.' || $part === '..' || strpos($part, '\\') !== false) { throw new \RuntimeException('Некорректный путь'); }
            $current .= DIRECTORY_SEPARATOR . $part;
            if (is_link($current)) { throw new \RuntimeException('Символические ссылки не поддерживаются'); }
            if (!is_dir($current) && !mkdir($current, 0755) && !is_dir($current)) { throw new \RuntimeException('Не удалось создать папку'); }
        }
        $real = realpath($current);
        if (!$real || strpos($real . DIRECTORY_SEPARATOR, $base) !== 0) { throw new \RuntimeException('Путь вне источника'); }
        return $real . DIRECTORY_SEPARATOR;
    }
    public function upload(string $input, string $name, array $cfg, string $token, string $fallback, int $resource=0): array
    {
        if (!extension_loaded('gd')) { throw new \RuntimeException('Нужна библиотека PHP GD'); }
        if (!is_file($input) || filesize($input) > $cfg['max_bytes']) { throw new \RuntimeException('Превышен размер файла',1003); }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($input);
        $types = ['image/jpeg' => ['jpg','imagecreatefromjpeg','imagejpeg'], 'image/png' => ['png','imagecreatefrompng','imagepng'], 'image/webp' => ['webp','imagecreatefromwebp','imagewebp']];
        if (!isset($types[$mime])) { throw new \RuntimeException('Допустимы JPG, PNG и WebP'); }
        [$ext, $read, $write] = $types[$mime];
        self::checkPhotoType($ext,$cfg);
        $given=strtolower(pathinfo($name,PATHINFO_EXTENSION));
        if (($given==='jpeg'?'jpg':$given)!==$ext || !in_array($given,SingleFile::extensions($cfg),true))
            throw new \RuntimeException('Расширение запрещено или не соответствует содержимому');
        $hash = hash_file('sha256', $input);
        $bucket = hash('sha256', $cfg['source'] . ':' . $cfg['base'] . ':' . $cfg['folder']);
        $profile = hash('sha256', json_encode([$cfg['edge'], $cfg['quality'], 'gd-v1-exif-strip']));
        if (!empty($cfg['filename'])) $profile=hash('sha256',$profile.self::stem($name,$fallback,$cfg));
        $lookup=function() use ($bucket,$hash,$profile,$token) {
            $existing=$this->query("SELECT * FROM {$this->prefix}files WHERE bucket=? AND original_hash=? AND profile=?",[$bucket,$hash,$profile])->fetch(\PDO::FETCH_ASSOC);
            if(!$existing)return null;
            if(!is_file($existing['path']))throw new \RuntimeException('Файл реестра отсутствует. Проверьте целостность хранилища.');
            $this->lease($token,$existing['id']);return $this->item($existing);
        };
        $existing=$this->locked($lookup);
        if($existing)return $existing;
        $id=bin2hex(random_bytes(16));$resource=max(0,$resource);$sub=$resource>0?$resource.'/':'_incoming/';
        $filename=self::stem($name,$fallback,$cfg).'-'.$id.'.'.$ext;
        $path=$this->safeDirectory($cfg['base'],$cfg['folder'].$sub).$filename;
        $thumbPath=$this->cachePath(['id'=>$id,'path'=>$path,'owner_resource'=>$resource]);
        $intent=['id'=>$id,'path'=>$path,'thumb'=>$thumbPath,'layout'=>2,'owner_resource'=>$resource];
        $this->locked(function() use ($token,$cfg,$id,$path,$thumbPath,$resource) {
            $count=(int)$this->query("SELECT COUNT(*) FROM {$this->prefix}leases WHERE token=?",[$token])->fetchColumn();
            if($count>=max(100,$cfg['max']*4))throw new \RuntimeException('Превышен лимит временных загрузок. Сохраните ресурс и откройте его заново.');
            $this->query("INSERT INTO {$this->prefix}pending(id,token,path,thumb,created,layout,owner_resource) VALUES(?,?,?,?,?,2,?)",[$id,$token,$path,$thumbPath,time(),$resource]);
        });
        $image=null;$main=null;$thumb=null;$registered=false;
        try {
            // GD work and filesystem writes do not hold the shared storage lock.
            $main=$this->readScaled($input,$ext,$cfg);
            foreach([[$main,$path]] as $pair) {
                $quality=$ext==='png'?6:($pair[1]===$thumbPath?min(85,$cfg['quality']):$cfg['quality']);
                if(!$write($pair[0],$pair[1],$quality))throw new \RuntimeException('Не удалось записать изображение');
                chmod($pair[1],0644);
            }
            $row=['id'=>$id,'bucket'=>$bucket,'original_hash'=>$hash,'profile'=>$profile,'path'=>$path,'thumb'=>$thumbPath,
                'url'=>$cfg['base_url'].$cfg['folder'].$sub.$filename,'thumb_url'=>'','source_id'=>$cfg['source'],'storage_base'=>$cfg['base'],'storage_folder'=>$cfg['folder'],'owner_resource'=>$resource,'layout'=>2,
                'width'=>imagesx($main),'height'=>imagesy($main),'bytes'=>filesize($path),'created'=>time()];
            return $this->locked(function() use ($lookup,$row,$token,$id,&$registered) {
                // Another request may have published identical bytes while GD was running.
                $existing=$lookup();
                if($existing)return $existing;
                $keys=array_keys($row);$this->db->beginTransaction();
                try {
                    $this->query('INSERT INTO '.$this->prefix.'files ('.implode(',',$keys).') VALUES('.implode(',',array_fill(0,count($keys),'?')).')',array_values($row));
                    $this->lease($token,$id);
                    $this->query("DELETE FROM {$this->prefix}pending WHERE id=?",[$id]);
                    $this->db->commit();$registered=true;
                }catch(\Throwable $e){$this->db->rollBack();throw $e;}
                return $this->item($row);
            });
        } finally {
            foreach([$image,$main,$thumb] as $handle)if(is_resource($handle) || is_object($handle))imagedestroy($handle);
            if(!$registered) {
                // A pending row survives hard process termination and is cleaned after 24h.
                try {
                    if(Paths::remove($intent,[$cfg['base']],$this->cacheRoot()))$this->query("DELETE FROM {$this->prefix}pending WHERE id=?",[$id]);
                }catch(\Throwable $e){$this->log('pending',['file'=>$id,'error'=>get_class($e),'reason'=>$e->getMessage()]);}
            }
        }
    }
    private static function checkPhotoType(string $ext,array $cfg): void
    {
        $allowed=SingleFile::extensions($cfg);
        if (!array_intersect(in_array($ext,['jpg','jpeg'],true)?['jpg','jpeg']:[$ext],$allowed))
            throw new \RuntimeException('Этот формат запрещён для поля или источника файлов');
    }

    public static function stem(string $name,string $fallback,array $cfg): string
    {
        if (empty($cfg['filename'])) return self::slug($name,$fallback);
        return self::slug(str_replace('{name}',self::slug($name,''),$cfg['filename']),'');
    }

    public function readScaled(string $input,string $ext,array $cfg)
    {
        $format=$ext==='jpg'?'jpeg':$ext;
        $read='imagecreatefrom'.$format;
        $write='image'.$format;
        if ($ext==='jpg' && !function_exists('exif_read_data')) { throw new \RuntimeException('Для JPEG требуется PHP EXIF'); }
        if (!function_exists($read) || !function_exists($write)) { throw new \RuntimeException('Формат не поддерживается библиотекой GD'); }
        $info = @getimagesize($input);
        if (!$info || $info[0]<1 || $info[1]<1) { throw new \RuntimeException('Не удалось прочитать размеры изображения'); }
        // GD cannot preserve animation: reject rather than silently flatten it.
        $bytes = $ext==='jpg' ? '' : file_get_contents($input);
        if (($ext === 'png' && strpos($bytes, 'acTL') !== false) || ($ext === 'webp' && strpos($bytes, 'ANIM') !== false)) { throw new \RuntimeException('Анимация пока не поддерживается'); }
        unset($bytes);
        $orientation=1;
        if($ext==='jpg'){$exif=@exif_read_data($input);$orientation=(int)($exif['Orientation'] ?? 1);unset($exif);}
        $limit=ImageMemory::limit((string)ini_get('memory_limit'));
        // An unlimited PHP worker still must not allocate unbounded GD buffers.
        if($limit<=0)$limit=256*1048576;
        $estimate=ImageMemory::estimate($info[0],$info[1],$cfg['edge'],in_array($orientation,[3,5,6,7,8],true));
        if($estimate>=PHP_INT_MAX-memory_get_usage(true))throw new \RuntimeException('Изображение требует слишком много памяти для обработки',1001);
        $needed=memory_get_usage(true)+$estimate;
        if($limit>0 && $needed>$limit)throw new \RuntimeException('Недостаточно памяти PHP для обработки. Лимит '.(int)ceil($limit/1048576).' МБ; требуется примерно '.(int)ceil($needed/1048576).' МБ. Загрузите изображение меньшего размера.',1001);
        $image=@$read($input);
        if(!$image)throw new \RuntimeException('Не удалось прочитать изображение');
        if($ext==='jpg') {
            $o=$orientation;
            if(in_array($o,[2,4,5,7],true))imageflip($image,in_array($o,[2,5,7],true)?IMG_FLIP_HORIZONTAL:IMG_FLIP_VERTICAL);
            $angle=[3=>180,5=>90,6=>-90,7=>-90,8=>90][$o] ?? 0;
            if($angle){$rotated=imagerotate($image,$angle,0);if(!$rotated)throw new \RuntimeException('Не удалось повернуть изображение');imagedestroy($image);$image=$rotated;unset($rotated);}
        }
        $main=$this->resize($image,$cfg['edge']);imagedestroy($image);$image=null;
        return $main;
    }

    private function resize($image, int $edge)
    {
        $w=imagesx($image); $h=imagesy($image); $scale=$edge > 0 ? min(1,$edge/max($w,$h)) : 1;
        $out=imagecreatetruecolor(max(1,(int)round($w*$scale)),max(1,(int)round($h*$scale)));
        imagealphablending($out,false); imagesavealpha($out,true);
        imagecopyresampled($out,$image,0,0,0,0,imagesx($out),imagesy($out),$w,$h);
        return $out;
    }
    public static function slug(string $name,string $fallback): string
    {
        // basename/pathinfo may strip initial Cyrillic characters in the C locale.
        $name=preg_replace('~^.*/~s','',str_replace('\\','/',$name));
        $name=preg_replace('/\.[^.]*$/D','',$name);
        if ($fallback!=='' && preg_match('/^(?:\d+|IMG[_-]?\d+|DSC[_-]?\d+)$/i',$name)) { $name=$fallback; }
        $ru=preg_split('//u','абвгдеёжзийклмнопрстуфхцчшщъыьэюя',-1,PREG_SPLIT_NO_EMPTY);
        $en=['a','b','v','g','d','e','yo','zh','z','i','y','k','l','m','n','o','p','r','s','t','u','f','kh','ts','ch','sh','sch','','y','','e','yu','ya'];
        $upper=preg_split('//u','АБВГДЕЁЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯ',-1,PREG_SPLIT_NO_EMPTY);
        $name=strtr($name,array_combine(array_merge($ru,$upper),array_merge($en,$en)));
        $name=trim(preg_replace('/[^a-z0-9]+/','-',strtolower($name)),'-');
        return substr($name ?: 'image',0,90);
    }
    /** Parse all TV values before changing any references: damaged JSON must prevent deletion. */
    public function syncResource(int $resource): void
    {
        $this->locked(function () use ($resource) {
            $refs=[];
            $modern=Compat::modern($this->modx);
            $table=$this->modx->getTableName(\MultiPic\Compat::name($this->modx,'modTemplateVarResource'));
            $q=$this->query("SELECT tmplvarid,value FROM {$table} WHERE contentid=?",[$resource]);
            foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $tv) {
                foreach (Gallery::collect($tv['value']) as $g) {
                    foreach ($g['items'] as $item) {
                        $id=$item['file'] ?? '';
                        if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D',$id) || (!$modern && !$this->file($id))) { throw new \RuntimeException('В галерее неизвестный файл'); }
                        $refs[(int)$tv['tmplvarid']][$id]=true;
                    }
                }
            }
            // Validate every distinct ID under the storage lock before removing old references.
            if ($modern && $refs) {
                $unique=[];
                foreach ($refs as $ids) $unique+=$ids;
                foreach (array_chunk(array_keys($unique),200) as $batch) {
                    $in=implode(',',array_fill(0,count($batch),'?'));
                    $count=$this->query("SELECT COUNT(*) FROM {$this->prefix}files WHERE id IN ($in)",$batch)->fetchColumn();
                    if ((int)$count!==count($batch)) throw new \RuntimeException('В галерее неизвестный файл');
                }
            }
            $this->db->beginTransaction();
            try {
                $this->query("DELETE FROM {$this->prefix}refs WHERE resource=?",[$resource]);
                foreach ($refs as $tv=>$ids) {
                    foreach (array_chunk(array_keys($ids),$modern ? 200 : 1) as $batch) {
                        $values=implode(',',array_fill(0,count($batch),'(?,?,?)'));
                        $args=[];
                        foreach ($batch as $id) array_push($args,$resource,$tv,$id);
                        $this->query("INSERT INTO {$this->prefix}refs(resource,tv,file) VALUES ".$values,$args);
                    }
                }
                $this->db->commit();
            } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
        });
    }
    public function deleteResource(int $id): void
    {
        $this->locked(function () use ($id) { $this->query("DELETE FROM {$this->prefix}refs WHERE resource=?",[$id]); });
    }
    public function lockSave(int $resource): void
    {
        $this->acquire();
        register_shutdown_function(function(){try{$this->release();}catch(\Throwable $e){}});
    }
    public function fingerprint(int $resource): string
    {
        $table=$this->modx->getTableName(\MultiPic\Compat::name($this->modx,'modTemplateVarResource'));
        $rows=$this->query("SELECT tmplvarid,value FROM {$table} WHERE contentid=? ORDER BY tmplvarid",[$resource])->fetchAll(\PDO::FETCH_ASSOC);
        return hash('sha256',json_encode($rows));
    }
    public function tokens(array $post): array
    {
        $tokens=json_decode($post['multipic_tokens'] ?? '[]',true);
        $tokens=is_array($tokens)?$tokens:[];
        foreach($post as $key=>$value)if(preg_match('/^tv[0-9]+$/D',(string)$key)) {
            foreach(Gallery::collect($value) as $g)if(!empty($g['session']))$tokens[]=$g['session'];
        }
        return array_values(array_unique(array_filter($tokens,function($t){return is_string($t)&&preg_match('/^[a-f0-9]{64}$/D',$t);})));
    }
    public function validatePosted(array $post, int $resource): void
    {
        $tokens=$this->tokens($post);
        $baseline=$resource?$this->fingerprint($resource):null;
        $caps=[];
        foreach(is_array($tokens)?$tokens:[] as $token) {
            $cap=$this->editor($token);
            if($cap && (int)$cap['user']===(int)$this->modx->user->get('id') && ((int)$cap['resource']===$resource || (!$resource && !$cap['resource']))) {
                if($resource && $cap['baseline']!==$baseline) { throw new \RuntimeException('Галерея уже изменена в другом окне. Обновите ресурс перед сохранением.'); }
                $caps[$token]=$cap;
            }
        }
        foreach($post as $key=>$value) {
            if(!preg_match('/^tv[0-9]+$/D',(string)$key))continue;
            foreach(Gallery::collect($value) as $g) {
                $tv=$this->modx->getObject(\MultiPic\Compat::name($this->modx,'modTemplateVar'),(int)($g['tv'] ?? 0));
                if(!$tv || $tv->get('type')!=='multipic' || !$tv->checkResourceGroupAccess()) { throw new \RuntimeException('Недоступное TV MultiPic'); }
                $doc=$resource ? $this->modx->getObject(\MultiPic\Compat::name($this->modx,'modResource'),$resource) : null;
                $context=$doc ? $doc->get('context_key') : ($post['context_key'] ?? 'web');
                $cfg=$this->config($tv,$context,$doc);
                if(count($g['items'])>$cfg['max'])throw new \RuntimeException('Превышен максимум изображений MultiPic');
                $seen=[];
                foreach($g['items'] as $item) {
                    $id=$item['file'] ?? '';
                    if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)||!is_bool($item['active'] ?? null))throw new \RuntimeException('Некорректные данные фотографии');
                    if(isset($seen[$id]))throw new \RuntimeException('Повтор изображения в галерее');
                    $seen[$id]=true;
                    $file=$this->file($id);
                    if(!$file)throw new \RuntimeException('Изображение не найдено в реестре');
                    $bucket=hash('sha256',$cfg['source'].':'.$cfg['base'].':'.$cfg['folder']);
                    // Existing references may belong to a previous folder configuration.
                    $already=$this->query("SELECT 1 FROM {$this->prefix}refs WHERE resource=? AND file=? LIMIT 1",[$resource,$id])->fetchColumn();
                    $leased=false;$reused=false;
                    foreach($caps as $token=>$cap) {
                        if((int)$cap['tv']===(int)$tv->get('id') && $this->query("SELECT 1 FROM {$this->prefix}leases WHERE token=? AND file=?",[$token,$id])->fetchColumn()){$leased=true;$reused=$reused || (bool)$this->query("SELECT reused FROM {$this->prefix}leases WHERE token=? AND file=?",[$token,$id])->fetchColumn();}
                    }
                    if(!$already && (!$leased || ($file['bucket']!==$bucket && !$reused)))throw new \RuntimeException('Нет привязки к загруженному изображению');
                    if(!$this->storage()->matches($file,$item) || !is_int($item['width'] ?? null) || $item['width']!==(int)$file['width'] || !is_int($item['height'] ?? null) || $item['height']!==(int)$file['height'])throw new \RuntimeException('Изменены служебные данные изображения');
                    foreach(['title','alt'] as $text)if(!is_string($item[$text] ?? null)||strlen($item[$text])>4000)throw new \RuntimeException('Некорректная подпись изображения');
                }
            }
        }
    }
    /** Read-only check: never repairs paths or removes files automatically. */
    public function integrity(int $limit=1000, string $after=''): array
    {
        $limit=max(1,min(10000,$limit));$bases=$this->storageBases();
        $q=$this->query("SELECT * FROM {$this->prefix}files WHERE id>? ORDER BY id LIMIT ".$limit,[$after]);
        $checked=0;$issues=[];$last=$after;
        while($row=$q->fetch(\PDO::FETCH_ASSOC)) {
            $checked++;$last=$row['id'];
            try {
                $pair=Paths::pair($row,$bases,$this->cacheRoot());
                if(!is_file($pair[0]))$issues[]=['file'=>$row['id'],'issue'=>'missing_image'];
            }catch(\Throwable $e){$issues[]=['file'=>$row['id'],'issue'=>'unsafe_or_moved_storage'];}
        }
        return ['checked'=>$checked,'issues'=>$issues,'next_after'=>$checked===$limit?$last:null];
    }
    /**
     * Constructor compositions and presets live outside TV values. Match IDs
     * even inside escaped MIGX JSON. This protects files without granting
     * editor access based on untrusted strings.
     */
    private function embeddedFiles(): array
    {
        if (!Compat::modern($this->modx)) return [];
        $ids=[];
        $collect=static function(string $json) use (&$ids) {
            preg_match_all('/(?<![a-f0-9])[a-f0-9]{32}(?![a-f0-9])/', $json, $matches);
            foreach ($matches[0] as $id) $ids[$id]=true;
        };
        $table=$this->modx->getTableName(Compat::name($this->modx,'modResource'));
        $cursor=0;
        do {
            $q=$this->query("SELECT id,properties FROM {$table} WHERE id>? AND properties LIKE ? ORDER BY id LIMIT 50",[$cursor,'%multipic%']);
            $count=0;
            while ($row=$q->fetch(\PDO::FETCH_ASSOC)) {
                $cursor=(int)$row['id'];
                $collect($row['properties']);
                $count++;
            }
        } while ($count===50);
        $catalog=$this->modx->getOption('table_prefix').'jrconstructor_catalog';
        if ($this->query('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?',[$catalog])->fetchColumn()) {
            $q=$this->query("SELECT payload FROM `{$catalog}` WHERE payload LIKE ?",['%multipic%']);
            while ($row=$q->fetch(\PDO::FETCH_ASSOC)) $collect($row['payload']);
        }
        return $ids;
    }
    public function cleanup(int $limit=100): array
    {
        $limit=max(1,min(1000,$limit));
        return $this->locked(function () use ($limit) {
            $cutoff=time()-86400;$removed=0;$failed=0;$pendingRemoved=0;
            $this->query("DELETE FROM {$this->prefix}leases WHERE touched<?",[$cutoff]);
            $this->query("DELETE FROM {$this->prefix}editors WHERE touched<?",[$cutoff]);
            $bases=$this->storageBases();
            $this->storage()->cleanAliases($limit);
            $q=$this->query("SELECT p.* FROM {$this->prefix}pending p LEFT JOIN {$this->prefix}editors e ON e.token=p.token WHERE p.created<? AND (e.token IS NULL OR e.touched<?) ORDER BY p.created LIMIT ".$limit,[$cutoff,$cutoff]);
            while($row=$q->fetch(\PDO::FETCH_ASSOC)) {
                try {
                    if($this->file($row['id']) || Paths::remove($row,$bases,$this->cacheRoot())) {
                        $this->query("DELETE FROM {$this->prefix}pending WHERE id=?",[$row['id']]);$pendingRemoved++;
                    } else $failed++;
                }catch(\Throwable $e){$failed++;$this->log('cleanup_pending',['file'=>$row['id'],'error'=>get_class($e),'reason'=>$e->getMessage()]);}
            }
            // Skip protected batches without starving later unreferenced files.
            $cursor=''; $candidates=[]; $embedded=null;
            do {
                $q=$this->query("SELECT f.* FROM {$this->prefix}files f WHERE f.id>? AND NOT EXISTS (SELECT 1 FROM {$this->prefix}refs r WHERE r.file=f.id) AND NOT EXISTS (SELECT 1 FROM {$this->prefix}leases l WHERE l.file=f.id) AND NOT EXISTS (SELECT 1 FROM {$this->prefix}moves m WHERE m.file=f.id AND m.state='planned') ORDER BY f.id LIMIT ".$limit,[$cursor]);
                $count=0;
                while ($row=$q->fetch(\PDO::FETCH_ASSOC)) {
                    $count++;
                    $cursor=$row['id'];
                    if ($embedded===null) $embedded=$this->embeddedFiles();
                    if (!isset($embedded[$cursor])) $candidates[$cursor]=$row;
                    if (count($candidates)===$limit) break;
                }
            } while ($count===$limit && count($candidates)<$limit);
            if(!$candidates)return ['removed'=>0,'failed'=>$failed,'pending_removed'=>$pendingRemoved];
            // Conservative rescan is retained, but only candidate references are repaired.
            // No fetchAll of all TVs, no per-item registry lookup and no full DELETE refs.
            $table=$this->modx->getTableName(\MultiPic\Compat::name($this->modx,'modTemplateVarResource'));
            $q=$this->query("SELECT contentid,tmplvarid,value FROM {$table} WHERE value LIKE ?",['%multipic%']);
            $used=[];
            while($row=$q->fetch(\PDO::FETCH_ASSOC)) {
                foreach(Gallery::collect($row['value']) as $g)foreach($g['items'] as $item) {
                    $id=$item['file'] ?? '';
                    if(!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D',$id))throw new \RuntimeException('Очистка остановлена: повреждена ссылка на файл');
                    if(isset($candidates[$id]))$used[$id][(int)$row['contentid'].':'.(int)$row['tmplvarid']]=[(int)$row['contentid'],(int)$row['tmplvarid']];
                }
            }
            foreach($used as $id=>$refs)foreach($refs as $ref)$this->query("INSERT IGNORE INTO {$this->prefix}refs(resource,tv,file) VALUES(?,?,?)",[$ref[0],$ref[1],$id]);
            foreach($candidates as $id=>$row) {
                if(isset($used[$id]))continue;
                try {
                    if(Paths::remove($row,$bases,$this->cacheRoot())){$this->query("DELETE FROM {$this->prefix}files WHERE id=?",[$id]);$removed++;}
                    else $failed++;
                }catch(\Throwable $e){$failed++;$this->log('cleanup_blocked',['file'=>$id,'error'=>get_class($e),'reason'=>$e->getMessage()]);}
            }
            return ['removed'=>$removed,'failed'=>$failed,'pending_removed'=>$pendingRemoved];
        });
    }
}
