<?php
declare(strict_types=1);
namespace Denavand\Core;
use PDO;
use RuntimeException;
final class Database {
 public static function connect(): PDO {
  $host=(string)(getenv('DENAVAND_DB_HOST')?:''); $name=(string)(getenv('DENAVAND_DB_NAME')?:'');
  $user=(string)(getenv('DENAVAND_DB_USER')?:''); $pass=(string)(getenv('DENAVAND_DB_PASSWORD')?:'');
  if($host===''||$name===''||$user==='') throw new RuntimeException('Database configuration is incomplete.',503);
  $charset='utf8mb4'; $dsn="mysql:host={$host};dbname={$name};charset={$charset}";
  return new PDO($dsn,$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_STRINGIFY_FETCHES=>false]);
 }
}
