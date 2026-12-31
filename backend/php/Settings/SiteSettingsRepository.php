<?php
declare(strict_types=1);

namespace Denavand\Settings;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final class SiteSettingsRepository
{
    public function __construct(private PDO $pdo) {}

    public function getPublicSiteSettings(): ?array
    {
        $stmt=$this->pdo->query('SELECT settings_json FROM site_settings WHERE id=1 LIMIT 1');
        $row=$stmt->fetch(PDO::FETCH_ASSOC);
        if(!$row)return null;
        $value=json_decode((string)$row['settings_json'],true);
        if(!is_array($value))return null;
        // Only explicitly public storefront fields may leave the server.
        $allowed=['brandName','persianName','slogan','contactEmail','contactPhone','address','instagram','shippingCost','freeShippingThreshold','currencyLabel','navigation','footer'];
        return array_intersect_key($value,array_flip($allowed));
    }

    public function getAdminSiteSettings(): ?array
    {
        $stmt=$this->pdo->query('SELECT settings_json FROM site_settings WHERE id=1 LIMIT 1');
        $row=$stmt->fetch(PDO::FETCH_ASSOC);
        if(!$row)return null;
        $value=json_decode((string)$row['settings_json'],true);
        return is_array($value)?$value:null;
    }

    public function saveSiteSettings(array $settings,int $actorUserId): array
    {
        $json=$this->encodePayload($settings,131072);
        $stmt=$this->pdo->prepare(
            'INSERT INTO site_settings(id,settings_json,updated_by) VALUES(1,?,?)
             ON DUPLICATE KEY UPDATE settings_json=VALUES(settings_json),updated_by=VALUES(updated_by)'
        );
        $stmt->execute([$json,$actorUserId]);
        return $settings;
    }

    public function getPublishedHomepage(): ?array
    {
        $stmt=$this->pdo->query('SELECT published_config,is_published,version,published_at FROM homepage_settings WHERE id=1 LIMIT 1');
        $row=$stmt->fetch(PDO::FETCH_ASSOC);
        if(!$row||!(bool)$row['is_published'])return null;
        $config=json_decode((string)$row['published_config'],true);
        if(!is_array($config))return null;
        return ['config'=>$config,'version'=>(int)$row['version'],'publishedAt'=>$row['published_at']];
    }

    public function getAdminHomepage(): array
    {
        $stmt=$this->pdo->query('SELECT draft_config,published_config,is_published,version,published_at,updated_at FROM homepage_settings WHERE id=1 LIMIT 1');
        $row=$stmt->fetch(PDO::FETCH_ASSOC);
        if(!$row)return ['draftConfig'=>null,'publishedConfig'=>null,'isPublished'=>false,'version'=>0,'publishedAt'=>null,'updatedAt'=>null];
        $draft=json_decode((string)$row['draft_config'],true);
        $published=json_decode((string)$row['published_config'],true);
        return [
            'draftConfig'=>is_array($draft)?$draft:null,
            'publishedConfig'=>is_array($published)?$published:null,
            'isPublished'=>(bool)$row['is_published'],
            'version'=>(int)$row['version'],
            'publishedAt'=>$row['published_at'],
            'updatedAt'=>$row['updated_at'],
        ];
    }

    public function saveHomepage(array $config,int $actorUserId,?int $expectedVersion,bool $publish): array
    {
        $json=$this->encodePayload($config,262144);
        $this->pdo->beginTransaction();
        try{
            // Materialize the singleton first so concurrent first saves serialize on its primary key.
            $this->pdo->exec("INSERT IGNORE INTO homepage_settings(id,draft_config,published_config,is_published,version) VALUES(1,'{}','{}',0,0)");
            $stmt=$this->pdo->query('SELECT draft_config,published_config,is_published,version,published_at FROM homepage_settings WHERE id=1 LIMIT 1 FOR UPDATE');
            $row=$stmt->fetch(PDO::FETCH_ASSOC);
            if(!$row)throw new RuntimeException('تنظیمات صفحه اصلی قابل بارگذاری نیست.',503);
            $currentVersion=(int)$row['version'];
            if($expectedVersion!==null&&$expectedVersion!==$currentVersion){
                throw new RuntimeException('نسخه تنظیمات صفحه اصلی تغییر کرده است؛ ابتدا اطلاعات را تازه‌سازی کنید.',409);
            }
            $nextVersion=$currentVersion+1;
            $published=$publish?$json:(string)$row['published_config'];
            $isPublished=$publish?1:(int)$row['is_published'];
            $publishedAt=$publish?gmdate('Y-m-d H:i:s'):$row['published_at'];
            $update=$this->pdo->prepare(
                'UPDATE homepage_settings SET draft_config=?,published_config=?,is_published=?,version=?,published_at=?,updated_by=? WHERE id=1'
            );
            $update->execute([$json,$published,$isPublished,$nextVersion,$publishedAt,$actorUserId]);
            $this->pdo->commit();
            return $this->getAdminHomepage();
        }catch(Throwable $e){
            if($this->pdo->inTransaction())$this->pdo->rollBack();
            throw $e;
        }
    }

    private function encodePayload(array $payload,int $maxBytes): string
    {
        try{$json=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR,32);}
        catch(Throwable $e){throw new InvalidArgumentException('ساختار تنظیمات JSON معتبر نیست.',0,$e);}
        if(strlen($json)>$maxBytes)throw new InvalidArgumentException('حجم تنظیمات از حد مجاز بیشتر است.');
        return $json;
    }
}
