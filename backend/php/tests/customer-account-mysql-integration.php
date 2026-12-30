<?php
declare(strict_types=1);

use Denavand\Account\CustomerAccountRepository;

require_once __DIR__ . '/../autoload.php';
$pdo=new PDO('mysql:host='.getenv('DB_HOST').';dbname='.getenv('DB_NAME').';charset=utf8mb4',(string)getenv('DB_USER'),(string)getenv('DB_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->prepare("INSERT INTO users(mobile,password_hash,role,is_active,mobile_verified_at) VALUES('09120000002',?,'customer',1,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE role='customer',is_active=1")->execute([password_hash('CustomerTest123',PASSWORD_DEFAULT)]);
$userId=(int)$pdo->query("SELECT id FROM users WHERE mobile='09120000002'")->fetchColumn();
$repo=new CustomerAccountRepository($pdo);
$profile=$repo->updateProfile($userId,['name'=>'مشتری یکپارچه','email'=>'customer@example.ir']);
if(($profile['name']??'')!=='مشتری یکپارچه'||($profile['email']??'')!=='customer@example.ir')throw new RuntimeException('Customer profile persistence failed.');
$a=$repo->saveAddress($userId,['title'=>'منزل','province'=>'تهران','city'=>'تهران','address'=>'خیابان آزمایشی، پلاک یک، واحد دو','postalCode'=>'1234567890']);
if(empty($a['isDefault']))throw new RuntimeException('First customer address was not made default.');
$b=$repo->saveAddress($userId,['title'=>'کارگاه','province'=>'خراسان رضوی','city'=>'قوچان','address'=>'خیابان آزمایشی دوم، پلاک سه، واحد چهار','postalCode'=>'9876543210','isDefault'=>true]);
$addresses=$repo->listAddresses($userId);$defaults=array_values(array_filter($addresses,static fn($x)=>$x['isDefault']));
if(count($defaults)!==1||($defaults[0]['id']??'')!==$b['id'])throw new RuntimeException('Customer default address uniqueness failed.');
$repo->deleteAddress($userId,(int)$b['id']);
$addresses=$repo->listAddresses($userId);
if(count($addresses)!==1||empty($addresses[0]['isDefault']))throw new RuntimeException('Default address was not reassigned after deletion.');
$pdo->prepare('DELETE FROM users WHERE id=?')->execute([$userId]);
echo "Customer profile and address CRUD/default-address integration tests passed.\\n";
