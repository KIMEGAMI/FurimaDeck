#!/usr/bin/env bash
# Invoked only by the approved, exact-main CD workflow.
set -euo pipefail
umask 077
stage=target
creds=''
trap 'rc=$?; if [[ -n "$creds" ]]; then rm -f -- "$creds"; fi; if ((rc)); then printf "BACKUP_FAILED_STAGE=%s\n" "$stage"; fi' EXIT
root=/var/www/furimadeck
mode="${1:-}"
expected="${2:-}"
prior_ref="${3:-}"
run_id="${4:-}"
[[ "$mode" == check || "$mode" == apply || "$mode" == check_existing || "$mode" == backup_existing ]]
[[ "$expected" =~ ^[0-9a-f]{40}$ && "$prior_ref" =~ ^cd-[0-9]+$ && "$run_id" =~ ^[0-9]+$ && "$EUID" != 0 ]]
cd "$root"
[[ "$(pwd -P)" == "$root" && -f .env && ! -L .env ]]
export GIT_OPTIONAL_LOCKS=0
[[ "$(git branch --show-current)" == main && -z "$(git status --porcelain)" && "$(git rev-parse HEAD)" == "$expected" ]]
echo TARGET_OK
stage=private_destination
home="$(getent passwd "$EUID" | cut -d: -f6)"
[[ "$home" == /home/* && "$home" != /home/ && "$home" == "$HOME" && -d "$home" && ! -L "$home" && "$(realpath -e "$home")" == "$home" ]]
[[ "$(stat -c '%u' "$home")" == "$EUID" ]]
homemode="$(stat -c '%a' "$home")"; (( (8#$homemode & 022) == 0 ))
base="$home/.furimadeck-cd-backups"
[[ -d "$base" && ! -L "$base" && "$(realpath -e "$base")" == "$base" && "$(stat -c '%u:%a' "$base")" == "$EUID:700" ]]
prior="$base/$prior_ref"
[[ -d "$prior" && ! -L "$prior" && "$(realpath -e "$prior")" == "$prior" && "$(stat -c '%u:%a' "$prior")" == "$EUID:700" ]]
for f in app.env database.sql storage.tar source-sha database-name image-policy SHA256SUMS; do [[ -f "$prior/$f" && ! -L "$prior/$f" && "$(stat -c '%u:%a' "$prior/$f")" == "$EUID:600" ]]; done
prior_sha="$(cat "$prior/source-sha")"
[[ "$prior_sha" =~ ^[0-9a-f]{40}$ && "$(cat "$prior/database-name")" == furimadeck ]]
(cd "$prior"; sha256sum app.env database.sql storage.tar source-sha database-name image-policy | cmp -s - SHA256SUMS)
if [[ "$mode" == check_existing || "$mode" == backup_existing ]]; then
    git merge-base --is-ancestor "$prior_sha" "$expected"
    [[ -r .env ]]
else
    [[ "$prior_sha" == "$expected" ]]
    cmp -s .env "$prior/app.env"
    [[ -w .env && -w "$root" && "$(stat -c '%u' .env)" == "$EUID" ]]
    envmode="$(stat -c '%a' .env)"; (( (8#$envmode & 027) == 0 ))
    envgid="$(stat -c '%g' .env)"
    dirmode="$(stat -c '%a' "$root")"
    if [[ " $(id -G) " != *" $envgid "* ]]; then
        [[ "$(stat -c '%g' "$root")" == "$envgid" ]] && (( (8#$dirmode & 2000) != 0 ))
    fi
    if command -v getfacl >/dev/null 2>&1; then
        acl="$(getfacl -cp -- .env 2>/dev/null)"
        if grep -Eq '^(user:[^:]+:|group:[^:]+:|mask::)' <<< "$acl"; then exit 1; fi
    fi
fi
[[ ! -e "$base/cd-$run_id" && ! -L "$base/cd-$run_id" ]]
echo PRIOR_BACKUP_AND_CONFIG_OK
stage=database_target
test -x /usr/bin/php && test -x /usr/bin/mariadb-dump
creds="$(mktemp "$base/.verify-client.XXXXXXXX")"
/usr/bin/php -d display_errors=0 -d log_errors=0 -f /dev/stdin -- "$mode" > "$creds" <<'PHP'
<?php
declare(strict_types=1);
error_reporting(0);
try {
    $root='/var/www/furimadeck';
    require $root.'/vendor/autoload.php';
    $env=Dotenv\Dotenv::createArrayBacked($root)->load();
    if (in_array($argv[1]??'', ['check_existing','backup_existing'], true)) {
        if (!in_array(strtolower($env['FURIMADECK_FREE_BETA_ENABLED']??'false'), ['true','1'], true)) throw new RuntimeException();
        foreach (['FURIMADECK_STRIPE_SECRET','FURIMADECK_STRIPE_WEBHOOK_SECRET','FURIMADECK_STRIPE_PRICE_ID','FURIMADECK_STRIPE_PORTAL_CONFIGURATION_ID'] as $key) {
            if (($env[$key]??'')!=='') throw new RuntimeException();
        }
    }
    if (!in_array($env['FURIMADECK_PRODUCT_IMAGE_DISK']??'local',['local','public'],true)) throw new RuntimeException();
    if (!empty($env['APP_CONFIG_CACHE']) && $env['APP_CONFIG_CACHE']!==$root.'/bootstrap/cache/config.php') throw new RuntimeException();
    $host=$env['FURIMADECK_DB_HOST']??'127.0.0.1';
    $port=$env['FURIMADECK_DB_PORT']??'3306';
    $db=$env['FURIMADECK_DB_DATABASE']??'furimadeck';
    $user=$env['FURIMADECK_DB_USERNAME']??'';
    $pass=$env['FURIMADECK_DB_PASSWORD']??'';
    if (($env['DB_CONNECTION']??'')!=='furimadeck' ||
        !in_array($env['FURIMADECK_DB_DRIVER']??'mysql',['mysql','mariadb'],true) ||
        !in_array($host,['localhost','127.0.0.1'],true) || !ctype_digit($port) ||
        (int)$port<1 || (int)$port>65535 || $db!=='furimadeck' ||
        ($env['FURIMADECK_DB_URL']??'')!=='' || ($env['FURIMADECK_DB_SOCKET']??'')!=='' || $user==='') throw new RuntimeException();
    foreach (['FURIMADECK_R2_BUCKET','PRODUCT_IMAGES_BUCKET','AWS_BUCKET'] as $k) if (!empty($env[$k])) throw new RuntimeException();
    if (!in_array($env['FILESYSTEM_DISK']??'local',['local','public'],true)) throw new RuntimeException();
    $pdo=new PDO('mysql:host='.$host.';port='.$port.';dbname=furimadeck;charset=utf8mb4',$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_TIMEOUT=>5]);
    $pdo->exec('SET TRANSACTION READ ONLY'); $pdo->beginTransaction();
    if ($pdo->query('SELECT DATABASE()')->fetchColumn()!=='furimadeck' ||
        (int)$pdo->query('SELECT COUNT(*) FROM product_images')->fetchColumn()!==0 ||
        (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='furimadeck' AND TABLE_TYPE='BASE TABLE' AND ENGINE!='InnoDB'")->fetchColumn()!==0) throw new RuntimeException();
    $pdo->rollBack();
    $quote=static function(string $s): string {
        if (str_contains($s,"\0")) throw new RuntimeException();
        return '"'.strtr($s,["\\"=>"\\\\","\""=>"\\\"","\r"=>"\\r","\n"=>"\\n","\t"=>"\\t","\b"=>"\\b"]).'"';
    };
    echo "[client]\n"."host=".$quote($host)."\nport=".$port."\nuser=".$quote($user)."\npassword=".$quote($pass)."\n";
} catch(Throwable) { exit(1); }
PHP
[[ -s "$creds" && "$(stat -c '%a' "$creds")" == 600 ]]
echo DB_TARGET_AND_IMAGE_POLICY_OK
stage=subscription_guard
test -x /usr/bin/mariadb
[[ "$(/usr/bin/mariadb --defaults-file="$creds" --batch --skip-column-names furimadeck --execute="SELECT COUNT(*) FROM users WHERE COALESCE(subscription_plan, '') NOT IN ('', 'inactive', 'free') OR COALESCE(subscription_status, '') NOT IN ('', 'inactive', 'canceled', 'cancelled', 'expired', 'incomplete_expired') OR COALESCE(stripe_subscription_id, '') != '' OR premium_ends_at > CURRENT_TIMESTAMP" 2>/dev/null)" == 0 ]]
if [[ "$mode" == check || "$mode" == check_existing ]]; then
    echo CUTOVER_PRECHECK_OK
    exit 0
fi
stage=maintenance_guard
[[ -f storage/framework/down && ! -L storage/framework/down ]]
for unit in furimadeck-queue.service furimadeck-scheduler.timer; do
    [[ "$(systemctl is-active "$unit" || true)" == inactive ]]
done
stage=new_private_backup
work="$base/cd-$run_id"
mkdir -m 700 -- "$work"
[[ "$(stat -c '%u:%a' "$work")" == "$EUID:700" ]]
stage=configuration_copy
envhash="$(sha256sum -- .env | cut -d' ' -f1)"
cp --no-clobber -- .env "$work/app.env"
[[ "$(sha256sum -- "$work/app.env" | cut -d' ' -f1)" == "$envhash" && "$(stat -c '%a' "$work/app.env")" == 600 ]]
stage=database_dump
/usr/bin/mariadb-dump --defaults-file="$creds" --single-transaction --quick --skip-lock-tables --skip-add-locks --no-tablespaces --skip-dump-date furimadeck > "$work/database.sql" 2>/dev/null
[[ -s "$work/database.sql" ]]
grep -q '^CREATE TABLE' "$work/database.sql"
echo DB_DUMP_OK
stage=local_storage
paths=()
for x in storage/app/private storage/app/public; do
    if [[ -e "$x" || -L "$x" ]]; then
        [[ -d "$x" && ! -L "$x" && "$(realpath -e "$x")" == "$root/$x" ]]
        [[ -z "$(find "$x" -type l -print -quit)" ]]
        paths+=("$x")
    fi
done
if (( ${#paths[@]} )); then
    tar -cf "$work/storage.tar" -- "${paths[@]}"
else
    tar -cf "$work/storage.tar" --files-from /dev/null
fi
tar -tf "$work/storage.tar" >/dev/null
echo STORAGE_ARCHIVE_OK
stage=post_backup_image_check
test -x /usr/bin/mariadb
[[ "$(/usr/bin/mariadb --defaults-file="$creds" --batch --skip-column-names furimadeck --execute='SELECT COUNT(*) FROM product_images' 2>/dev/null)" == 0 ]]
stage=metadata
[[ "$(sha256sum -- .env | cut -d' ' -f1)" == "$envhash" && "$(git rev-parse HEAD)" == "$expected" ]]
printf '%s\n' "$expected" > "$work/source-sha"
printf '%s\n' "furimadeck" > "$work/database-name"
printf '%s\n' "local storage archive; no external bucket or image rows at start" > "$work/image-policy"
rm -f -- "$creds"; creds=''
(cd "$work"; sha256sum app.env database.sql storage.tar source-sha database-name image-policy > SHA256SUMS; sha256sum -c SHA256SUMS >/dev/null)
[[ "$(stat -c '%u:%a' "$work")" == "$EUID:700" ]]
echo BACKUP_CHECKSUMS_OK
printf 'BACKUP_REFERENCE=cd-%s\n' "$run_id"
echo BACKUP_COMPLETE
if [[ "$mode" == backup_existing ]]; then
    cmp -s .env "$work/app.env"
    echo EXISTING_BETA_BACKUP_ONLY_COMPLETE
    exit 0
fi
stage=atomic_configuration
if command -v getfacl >/dev/null 2>&1; then
    acl="$(getfacl -cp -- .env 2>/dev/null)"
    if grep -Eq '^(user:[^:]+:|group:[^:]+:|mask::)' <<< "$acl"; then exit 1; fi
fi
[[ "$(git rev-parse HEAD)" == "$expected" ]]
cmp -s .env "$work/app.env"
/usr/bin/php -d display_errors=0 -d log_errors=0 -f /dev/stdin -- "$root" "$work/app.env" <<'PHP'
<?php
declare(strict_types=1);
error_reporting(0);
$tmp=null;
try {
    [,$root,$original]=$argv;
    require $root.'/vendor/autoload.php';
    $path=$root.'/.env';
    $before=file_get_contents($path);
    if ($before===false || $before!==file_get_contents($original) || is_link($path)) throw new RuntimeException();
    $stat=stat($path);
    if ($stat===false || ($stat['mode'] & 0027)!==0 || !is_writable($path)) throw new RuntimeException();
    $values=Dotenv\Dotenv::createArrayBacked($root)->load();
    if (!empty($values['APP_CONFIG_CACHE']) && $values['APP_CONFIG_CACHE']!==$root.'/bootstrap/cache/config.php') throw new RuntimeException();
    $change=['FURIMADECK_FREE_BETA_ENABLED'=>'true','FURIMADECK_STRIPE_SECRET'=>'','FURIMADECK_STRIPE_WEBHOOK_SECRET'=>'','FURIMADECK_STRIPE_PRICE_ID'=>'','FURIMADECK_STRIPE_PORTAL_CONFIGURATION_ID'=>''];
    $new=$before;
    foreach ($change as $key=>$value) {
        $pattern='/^[ \t]*(?:export[ \t]+)?'.preg_quote($key,'/').'[ \t]*=[^\r\n]*/m';
        $seen=0;
        $new=preg_replace_callback($pattern,static function() use ($key,$value,&$seen): string {
            return ++$seen===1 ? $key.'='.$value : '';
        },$new,-1,$count);
        if ($new===null || ($count>1 && ($key!=='FURIMADECK_STRIPE_WEBHOOK_SECRET' || $count!==2))) throw new RuntimeException();
        if ($count===0) $new.=(str_ends_with($new,"\n")?'':"\n").$key.'='.$value."\n";
    }
    if (!is_string($tmp=tempnam($root,'.env.cd-'))) throw new RuntimeException();
    if (dirname(realpath($tmp))!==$root || file_put_contents($tmp,$new,LOCK_EX)!==strlen($new)) throw new RuntimeException();
    clearstatcache(true,$tmp);
    $created=stat($tmp);
    if ($created===false || ($created['gid']!==$stat['gid'] && !chgrp($tmp,$stat['gid']))) throw new RuntimeException();
    if (!chmod($tmp,$stat['mode']&0777)) throw new RuntimeException();
    clearstatcache(true,$tmp);
    $tstat=stat($tmp);
    if ($tstat['uid']!==$stat['uid'] || $tstat['gid']!==$stat['gid'] || ($tstat['mode']&0777)!==($stat['mode']&0777)) throw new RuntimeException();
    $after=Dotenv\Dotenv::createArrayBacked($root,basename($tmp))->load();
    foreach ($change as $key=>$value) if (!array_key_exists($key,$after) || $after[$key]!==$value) throw new RuntimeException();
    foreach ($change as $key=>$value) { unset($values[$key],$after[$key]); }
    ksort($values);ksort($after);
    if ($values!==$after || file_get_contents($path)!==$before) throw new RuntimeException();
    if (!rename($tmp,$path)) throw new RuntimeException();
    $tmp=null;
    echo "BETA_CONFIG_ONLY_UPDATED\n";
} catch (Throwable) { if ($tmp!==null && is_file($tmp)) unlink($tmp); exit(1); }
PHP

echo CUTOVER_CONFIG_COMPLETE
