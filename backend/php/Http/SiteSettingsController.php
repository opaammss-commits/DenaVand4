<?php
declare(strict_types=1);

namespace Denavand\Http;

use Denavand\Auth\AuthMiddleware;
use Denavand\Settings\SiteSettingsRepository;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class SiteSettingsController
{
    public function __construct(private SiteSettingsRepository $settings,private AuthMiddleware $auth) {}

    public function publicSite(): void
    {
        Router::json(200,['ok'=>true,'settings'=>$this->settings->getPublicSiteSettings()]);
    }

    public function adminSite(): void
    {
        $this->auth->requireAdminPermission('site.settings.manage');
        Router::json(200,['ok'=>true,'settings'=>$this->settings->getPublicSiteSettings()]);
    }

    public function saveSite(): void
    {
        $this->auth->verifySameOrigin();
        $actor=$this->auth->requireAdminPermission('site.settings.manage');
        try{
            $body=$this->body();
            $settings=$body['settings']??null;
            if(!is_array($settings))throw new InvalidArgumentException('ساختار تنظیمات سایت معتبر نیست.');
            Router::json(200,['ok'=>true,'settings'=>$this->settings->saveSiteSettings($settings,(int)$actor['userId'])]);
        }catch(Throwable $e){$this->fail($e);}
    }

    public function publicHomepage(): void
    {
        Router::json(200,['ok'=>true,'homepage'=>$this->settings->getPublishedHomepage()]);
    }

    public function adminHomepage(): void
    {
        $this->auth->requireAdminPermission('site.settings.manage');
        Router::json(200,['ok'=>true,'homepage'=>$this->settings->getAdminHomepage()]);
    }

    public function saveHomepage(): void
    {
        $this->auth->verifySameOrigin();
        $actor=$this->auth->requireAdminPermission('site.settings.manage');
        try{
            $body=$this->body();
            $config=$body['config']??null;
            if(!is_array($config))throw new InvalidArgumentException('ساختار صفحه اصلی معتبر نیست.');
            $expected=isset($body['expectedVersion'])?(int)$body['expectedVersion']:null;
            $publish=($body['publish']??false)===true;
            Router::json(200,['ok'=>true,'homepage'=>$this->settings->saveHomepage($config,(int)$actor['userId'],$expected,$publish)]);
        }catch(Throwable $e){$this->fail($e);}
    }

    private function body(): array
    {
        $raw=file_get_contents('php://input');
        if(!is_string($raw)||strlen($raw)>300000)throw new InvalidArgumentException('درخواست خالی یا بیش از حد بزرگ است.');
        $value=json_decode($raw,true);
        if(!is_array($value))throw new InvalidArgumentException('بدنه درخواست باید JSON معتبر باشد.');
        return $value;
    }

    private function fail(Throwable $e): void
    {
        $code=(int)$e->getCode();
        if($e instanceof InvalidArgumentException)$code=422;
        if(!in_array($code,[400,401,403,404,409,422,429,503],true))$code=500;
        Router::json($code,['ok'=>false,'code'=>'SITE_SETTINGS_FAILED','message'=>$code>=500?'خطای داخلی تنظیمات سایت.':$e->getMessage()]);
    }
}
