<?php
declare(strict_types=1);

use Denavand\Settings\SiteSettingsRepository;

require_once __DIR__ . '/../autoload.php';

$pdo=new PDO(
    'mysql:host='.getenv('DB_HOST').';dbname='.getenv('DB_NAME').';charset=utf8mb4',
    (string)getenv('DB_USER'),
    (string)getenv('DB_PASSWORD'),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]
);
$repo=new SiteSettingsRepository($pdo);
try{
    $site=['brandName'=>'DENAVAND','footer'=>['description'=>'متن آزمایشی'],'navigation'=>[['label'=>'فروشگاه','href'=>'/pages/shop.html']],'internalSecret'=>'must-not-be-public'];
    $saved=$repo->saveSiteSettings($site,1);
    $publicSite=$repo->getPublicSiteSettings();
    $adminSite=$repo->getAdminSiteSettings();
    if(($saved['brandName']??'')!=='DENAVAND'||($publicSite['brandName']??'')!=='DENAVAND'||isset($publicSite['internalSecret'])
        ||($adminSite['internalSecret']??'')!=='must-not-be-public'){
        throw new RuntimeException('Site settings persistence or public-field isolation failed.');
    }

    $draft=['hero'=>['title'=>'پیش‌نویس اولیه'],'sections'=>[['id'=>'featured']]];
    $first=$repo->saveHomepage($draft,1,0,false);
    if((int)$first['version']!==1||$first['isPublished']||$repo->getPublishedHomepage()!==null){
        throw new RuntimeException('Homepage draft was incorrectly published.');
    }

    try{
        $repo->saveHomepage(['hero'=>['title'=>'stale']],1,0,true);
        throw new RuntimeException('Stale homepage version was accepted.');
    }catch(RuntimeException $e){
        if((int)$e->getCode()!==409)throw $e;
    }

    $published=$repo->saveHomepage($draft,1,1,true);
    $public=$repo->getPublishedHomepage();
    if((int)$published['version']!==2||!$published['isPublished']||($public['config']['hero']['title']??'')!=='پیش‌نویس اولیه'){
        throw new RuntimeException('Homepage publishing or public read failed.');
    }

    $nextDraft=['hero'=>['title'=>'پیش‌نویس بعدی'],'sections'=>[['id'=>'new-section']]];
    $savedDraft=$repo->saveHomepage($nextDraft,1,2,false);
    $publicAfterDraft=$repo->getPublishedHomepage();
    if((int)$savedDraft['version']!==3||($savedDraft['draftConfig']['hero']['title']??'')!=='پیش‌نویس بعدی'
        ||($publicAfterDraft['config']['hero']['title']??'')!=='پیش‌نویس اولیه'){
        throw new RuntimeException('Saving a new draft overwrote the published homepage.');
    }

    try{$repo->saveSiteSettings(['oversized'=>str_repeat('x',140000)],1);throw new RuntimeException('Oversized site settings were accepted.');}
    catch(InvalidArgumentException){}

}finally{
    $pdo->exec('DELETE FROM site_settings WHERE id=1');
    $pdo->exec('DELETE FROM homepage_settings WHERE id=1');
}
echo "Site settings persistence, homepage draft/publish, optimistic versioning and payload limits tests passed.\\n";
