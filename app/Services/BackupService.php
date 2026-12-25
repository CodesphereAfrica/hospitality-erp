<?php

namespace App\Services;

use App\Models\BackupRun;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/** Encrypted full backups: database dump plus tenant files. Restores into any database you name. */
class BackupService
{
    private const CHUNK = 65536;

    private function key(): string
    {
        $k = config('erp.backup_key') ?: throw new DomainException('Set BACKUP_KEY (php -r "echo base64_encode(random_bytes(32));") and keep a copy outside this server.');
        $raw = base64_decode($k, true);
        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) throw new DomainException('BACKUP_KEY must be 32 bytes, base64 encoded.');
        return $raw;
    }

    /** Finds the database client on Linux, macOS or Windows. Set DB_TOOLS_PATH when it is not on the PATH (XAMPP: C:\\xampp\\mysql\\bin). */
    private function tool(string ...$names): string
    {
        $extra = array_filter([config('erp.db_tools_path')]);
        foreach ($names as $n) if ($p = (new \Symfony\Component\Process\ExecutableFinder)->find($n, null, $extra)) return $p;
        throw new DomainException(implode(' or ', $names).' was not found. Set DB_TOOLS_PATH in .env.');
    }

    private function cnf(): string
    {
        $c = config('database.connections.'.config('database.default'));
        $f = tempnam(sys_get_temp_dir(), 'cnf');
        chmod($f, 0600);
        file_put_contents($f, "[client]\nhost=\"{$c['host']}\"\nport={$c['port']}\nuser=\"{$c['username']}\"\npassword=\"".addcslashes((string) $c['password'], '"\\')."\"\n");
        return $f;
    }

    public function run(): BackupRun
    {
        $key = $this->key();
        $name = 'backups/'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(3)).'.erpbak';
        $run = BackupRun::create(['path' => $name, 'status' => 'running']);
        $cnf = $this->cnf();
        $dir = sys_get_temp_dir().'/erpbak'.bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        try {
            $db = config('database.connections.'.config('database.default').'.database');
            $dump = $this->tool('mariadb-dump', 'mysqldump');
            (new Process([$dump, "--defaults-extra-file=$cnf", '--single-transaction', '--quick', '--triggers', '--hex-blob', "--result-file=$dir/database.sql", $db], timeout: 3600))->mustRun();
            $zip = new \ZipArchive;
            $zip->open("$dir/all.zip", \ZipArchive::CREATE);
            $zip->addFile("$dir/database.sql", 'database.sql');
            foreach (Storage::allFiles('tenants') as $f) if (! str_contains($f, '/exports/')) $zip->addFile(Storage::path($f), "files/$f");
            $zip->close();
            Storage::makeDirectory('backups');
            $this->encrypt("$dir/all.zip", Storage::path($name), $key);
            $run->update(['status' => 'ok', 'bytes' => Storage::size($name), 'sha256' => hash_file('sha256', Storage::path($name))]);
            $this->decrypt(Storage::path($name), "$dir/check.zip", $key); // prove it opens before trusting it
            if (hash_file('sha256', "$dir/check.zip") !== hash_file('sha256', "$dir/all.zip")) throw new DomainException('Verification failed.');
            $run->update(['verified_at' => now()]);
            $this->prune();
        } catch (\Throwable $e) {
            $run->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 1000)]);
            report($e);
        } finally {
            @unlink($cnf);
            array_map('unlink', glob("$dir/*"));
            @rmdir($dir);
        }
        return $run->refresh();
    }

    /** Loads a backup into $database, which must exist and be empty. */
    public function restore(string $path, string $database, ?string $filesTo = null): void
    {
        if (! preg_match('/^[A-Za-z0-9_]+$/', $database)) throw new DomainException('Invalid database name.');
        $tmp = tempnam(sys_get_temp_dir(), 'rst');
        $dir = $tmp.'d';
        mkdir($dir, 0700);
        $cnf = $this->cnf();
        try {
            $this->decrypt($path, $tmp, $this->key());
            $zip = new \ZipArchive;
            if ($zip->open($tmp) !== true) throw new DomainException('Not a valid backup.');
            $zip->extractTo($dir);
            $zip->close();
            $cli = $this->tool('mariadb', 'mysql');
            $count = (new Process([$cli, "--defaults-extra-file=$cnf", '-N', '-e', "select count(*) from information_schema.tables where table_schema='$database'"]))->mustRun()->getOutput();
            if ((int) $count > 0) throw new DomainException("Database $database is not empty.");
            $in = fopen("$dir/database.sql", 'r');
            (new Process([$cli, "--defaults-extra-file=$cnf", $database], null, null, $in, 3600))->mustRun();
            if ($filesTo && is_dir("$dir/files")) \Illuminate\Support\Facades\File::copyDirectory("$dir/files", $filesTo);
        } finally {
            @unlink($tmp); @unlink($cnf);
            \Illuminate\Support\Facades\File::deleteDirectory($dir);
        }
    }

    private function encrypt(string $in, string $out, string $key): void
    {
        [$st, $head] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        $r = fopen($in, 'rb'); $w = fopen($out, 'wb');
        fwrite($w, 'ERPB1'.$head);
        do {
            $c = (string) fread($r, self::CHUNK);
            $end = feof($r);
            fwrite($w, sodium_crypto_secretstream_xchacha20poly1305_push($st, $c, '', $end ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : 0));
        } while (! $end);
        fclose($r); fclose($w);
    }

    private function decrypt(string $in, string $out, string $key): void
    {
        $r = fopen($in, 'rb'); $w = fopen($out, 'wb');
        if (fread($r, 5) !== 'ERPB1') throw new DomainException('Not a backup file.');
        $st = sodium_crypto_secretstream_xchacha20poly1305_init_pull(fread($r, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES), $key);
        $tag = null;
        while (! feof($r) && ($c = fread($r, self::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES)) !== '') {
            $x = sodium_crypto_secretstream_xchacha20poly1305_pull($st, $c);
            if ($x === false) throw new DomainException('The backup is damaged or the key is wrong.');
            [$m, $tag] = $x;
            fwrite($w, $m);
        }
        fclose($r); fclose($w);
        if ($tag !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) throw new DomainException('The backup is incomplete.');
    }

    private function prune(): void
    {
        $keep = max(1, (int) config('erp.backup_keep'));
        foreach (BackupRun::where('status', 'ok')->orderByDesc('id')->skip($keep)->take(1000)->get() as $old) {
            Storage::delete($old->path);
            $old->update(['status' => 'pruned']);
        }
    }
}
