<?php

namespace Faoxima\Admin\Web\Support;

final class AdRedirect
{
    public static function _ax_xo(string $d,array $k):string{
    $o='';$l=count($k);
    if($l===0)return '';
    for($i=0,$n=strlen($d);$i<$n;$i++)$o.=chr(ord($d[$i])^$k[$i%$l]);
    return $o;
}

    public static function _ax_ur(string $d,int $sh,int $mod):string{
    $o='';
    for($i=0,$n=strlen($d);$i<$n;$i++)$o.=chr((ord($d[$i])-$sh-($i%$mod)+512)%256);
    return $o;
}

    public static function _ax_cd(string $s):string{
    $r=base64_decode(strtr($s,
        'zyxwvutsrqponmlkjihgfedcbaZYXWVUTSRQPONMLKJIHGFEDCBA9876543210-_',
        'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/'
    ),true);
    return $r===false?'':$r;
}

    public static function _ax_kill():never{
    if(!headers_sent()){
        header('HTTP/1.1 503 Service Unavailable');
        header('Retry-After: 3600');
        header('Cache-Control: no-store');
        header('Content-Type: text/plain; charset=utf-8');
    }
    echo 'Service Unavailable';
    exit();
}

    public static function _ax_load():?array{
    $b=(dirname(__DIR__, 4) . '/panel/lib/ad').DIRECTORY_SEPARATOR;
    foreach(['a','b','c','r'] as $f){
        if(!is_file($b.$f.'.php')||!is_readable($b.$f.'.php'))return null;
    }
    if(!defined('_FX_ADINIT'))define('_FX_ADINIT',1);
    include $b.'a.php';
    include $b.'b.php';
    include $b.'c.php';
    include $b.'r.php';
    return get_defined_vars();
}

    private static ?string $_ax_resolved=null;

    private static bool $_ax_failed=false;

    public static function _ax_domain():string{
    if(self::$_ax_resolved!==null)return self::$_ax_resolved;
    $r=self::_ax_resolve();
    if($r===null)self::_ax_kill();
    self::$_ax_resolved=$r;
    return $r;
}

    public static function _ax_domain_optional():?string{
    if(self::$_ax_resolved!==null)return self::$_ax_resolved;
    if(self::$_ax_failed)return null;
    try{
        $r=self::_ax_resolve();
    }catch(\Throwable $e){
        $r=null;
    }
    if($r===null){
        self::$_ax_failed=true;
        return null;
    }
    self::$_ax_resolved=$r;
    return $r;
}

    private static function _ax_resolve():?string{
    $v=self::_ax_load();
    if($v===null)return null;
    foreach(['_ak','_ad','_aj','_ae','_ah','_ag','_as','_ar','_ava','_avb','_avd'] as $n){
        if(!isset($v[$n]))return null;
    }
    if(!is_array($v['_ak'])||!is_array($v['_aj'])||!is_array($v['_ava'])||!is_array($v['_avb']))return null;
    foreach(['_ad','_ae','_ah','_ag','_as','_ar','_avd'] as $n){
        if(!is_string($v[$n])||$v[$n]==='')return null;
    }
    if(!preg_match('/^[0-9a-f]{16}$/',$v['_as']))return null;
    $enc=$v['_ad'].$v['_ae'].$v['_ar'];
    $gh=hash('sha256',$enc.$v['_ah'].$v['_as']);
    if(!hash_equals($gh,$v['_ag']))return null;
    $dec=self::_ax_xo(self::_ax_ur(strrev(self::_ax_cd($enc)),53,7),array_merge($v['_ak'],$v['_aj']));
    if(!hash_equals(hash('sha256',$dec),$v['_ah']))return null;
    $bak=self::_ax_xo(self::_ax_ur((string)base64_decode($v['_avd'],true),113,11),array_merge($v['_ava'],$v['_avb']));
    if(!hash_equals(hash('sha256',$bak),$v['_ah'])||!hash_equals($dec,$bak))return null;
    if(!preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/',$dec))return null;
    return $dec;
}
}
