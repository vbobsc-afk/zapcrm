<?php
class DB {
    private static ?PDO $pdo = null;
    private static int $company = 1;
    public static function connect(): PDO {
        if (self::$pdo) return self::$pdo;
        $dsn = "mysql:host=".env("DB_HOST","localhost").";port=".env("DB_PORT","3306").";dbname=".env("DB_NAME").";charset=utf8mb4";
        self::$pdo = new PDO($dsn, env("DB_USER"), env("DB_PASS"), [
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES=>false,
        ]);
        return self::$pdo;
    }
    public static function setCompany(int $id): void { self::$company = $id; }
    public static function getCompany(): int { return self::$company; }
    public static function run(string $sql, array $p=[]): PDOStatement {
        $st = self::connect()->prepare($sql); $st->execute($p); return $st;
    }
    public static function rows(string $sql, array $p=[]): array { return self::run($sql,$p)->fetchAll(); }
    public static function row(string $sql, array $p=[]): ?array { $r=self::run($sql,$p)->fetch(); return $r?:null; }
    public static function val(string $sql, array $p=[]): mixed { return self::run($sql,$p)->fetchColumn(); }
    public static function insert(string $table, array $data): int {
        if (!isset($data["company_id"])) {
            try {
                $cols = self::run("SHOW COLUMNS FROM `$table` LIKE \"company_id\"")->fetch();
                if ($cols) $data["company_id"] = self::$company;
            } catch(Throwable) {}
        }
        $cols = implode(",", array_map(fn($c)=>"`$c`", array_keys($data)));
        $vals = implode(",", array_fill(0, count($data), "?"));
        self::run("INSERT INTO `$table` ($cols) VALUES ($vals)", array_values($data));
        return (int)self::connect()->lastInsertId();
    }
    public static function update(string $table, array $data, string $where, array $wp=[]): int {
        if (!$data) return 0;
        $set = implode(",", array_map(fn($c)=>"`$c`=?", array_keys($data)));
        return self::run("UPDATE `$table` SET $set WHERE $where", array_merge(array_values($data),$wp))->rowCount();
    }
    public static function delete(string $table, string $where, array $wp=[]): int {
        return self::run("DELETE FROM `$table` WHERE $where", $wp)->rowCount();
    }
    public static function softDelete(string $table, string $where, array $wp=[]): int {
        return self::update($table, ["deleted_at"=>date("Y-m-d H:i:s")], $where, $wp);
    }
    public static function paginate(string $sql, array $p, int $page, int $per=25): array {
        $total = (int)self::val("SELECT COUNT(*) FROM ($sql) _t", $p);
        $offset = ($page-1)*$per;
        $rows = self::rows("$sql LIMIT $per OFFSET $offset", $p);
        return ["data"=>$rows,"total"=>$total,"per_page"=>$per,"page"=>$page,"pages"=>max(1,(int)ceil($total/$per))];
    }
    public static function upsert(string $table, array $data, array $upd=[]): int {
        if (!isset($data["company_id"])) {
            try { $c=self::run("SHOW COLUMNS FROM `$table` LIKE \"company_id\"")->fetch(); if($c)$data["company_id"]=self::$company; } catch(Throwable){}
        }
        $cols=implode(",",array_map(fn($c)=>"`$c`",array_keys($data)));
        $vals=implode(",",array_fill(0,count($data),"?"));
        $upCols=$upd?:array_keys($data);
        $updates=implode(",",array_map(fn($c)=>"`$c`=VALUES(`$c`)",$upCols));
        self::run("INSERT INTO `$table` ($cols) VALUES ($vals) ON DUPLICATE KEY UPDATE $updates",array_values($data));
        return (int)self::connect()->lastInsertId();
    }
    public static function begin(): void { self::connect()->beginTransaction(); }
    public static function commit(): void { self::connect()->commit(); }
    public static function rollback(): void { self::connect()->rollBack(); }
}
