<?php
declare(strict_types=1);
namespace Denavand\Auth;
use RuntimeException;
final class Rbac {
 private const PERMISSIONS=[
  'owner'=>['*'],
  'customer_support'=>['customers.read','customers.support','orders.read'],
  'order_manager'=>['orders.read','orders.update_status','products.read','inventory.manage','production.manage','lasercalc.read']
 ];
 public static function permissionsFor(string $role): array { return self::PERMISSIONS[$role]??[]; }
 public static function allows(string $role,string $permission): bool { $list=self::permissionsFor($role);return in_array('*',$list,true)||in_array($permission,$list,true); }
 public static function requireAdmin(?array $session): array { if(!$session||!isset($session['user']))throw new RuntimeException('ابتدا وارد حساب مدیر شوید.',401);$role=(string)($session['user']['role']??'');if(!isset(self::PERMISSIONS[$role]))throw new RuntimeException('دسترسی مدیریت مجاز نیست.',403);return $session['user']; }
 public static function requirePermission(?array $session,string $permission): array { $user=self::requireAdmin($session);if(!self::allows((string)$user['role'],$permission))throw new RuntimeException('نقش کاربری شما مجوز انجام این عملیات را ندارد.',403);return $user; }
}
