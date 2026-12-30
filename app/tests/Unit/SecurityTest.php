<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Http\Request;
use App\Security\AuthorizationPolicy;
use App\Security\ConfidentialDataFilter;
use App\Security\RolePermissions;
use App\Tests\TestCase;

final class SecurityTest extends TestCase
{
    public function testRolesContainOnlyTheirFixedPermissions():void
    {
        $this->assertTrue(RolePermissions::allows('admin','users.manage'));
        $this->assertTrue(RolePermissions::allows('office','offers.write'));
        $this->assertTrue(RolePermissions::allows('office','costs.read'));
        $this->assertTrue(!RolePermissions::allows('office','users.manage'));
        $this->assertTrue(RolePermissions::allows('technician','orders.read'));
        $this->assertTrue(RolePermissions::allows('technician','reports.write'));
        $this->assertTrue(RolePermissions::allows('technician','reports.read'));
        $this->assertTrue(RolePermissions::allows('office','employees.manage'));
        $this->assertTrue(!RolePermissions::allows('technician','offers.write'));
        $this->assertTrue(!RolePermissions::allows('technician','costs.read'));
    }

    public function testRoutesRequireGranularPermissions():void
    {
        $write=new Request('PUT','/api/offers/id',[],[],[],'');
        $internalPdf=new Request('POST','/api/offers/id/calculation-pdf',[],[],[],'');
        $reportWrite=new Request('PUT','/api/daily-reports/id',[],[],[],'');
        $this->assertSame(['offers.write'],AuthorizationPolicy::required($write));
        $this->assertSame(['offers.read','costs.read'],AuthorizationPolicy::required($internalPdf));
        $this->assertSame(['reports.write'],AuthorizationPolicy::required($reportWrite));
        $denied=AuthorizationPolicy::deniedResponse($write);$this->assertSame(403,$denied->status);$this->assertTrue(str_contains($denied->body,'Keine Berechtigung'));
    }

    public function testConfidentialOfferDataIsRemovedRecursively():void
    {
        $filtered=ConfidentialDataFilter::offer(['calculation'=>['netTotal'=>'10.00','totalCosts'=>'4.00','contributionMargin'=>'6.00','analysis'=>['laborHours'=>'1.000']],'nodes'=>[['components'=>[['name'=>'Lohn','costPrice'=>'4.00','salesPrice'=>'10.00']]]]]);
        $this->assertSame('10.00',$filtered['calculation']['netTotal']);
        $this->assertTrue(!isset($filtered['calculation']['totalCosts'],$filtered['calculation']['contributionMargin'],$filtered['calculation']['analysis']));
        $this->assertTrue(!isset($filtered['nodes'][0]['components'][0]['costPrice']));
        $this->assertSame('10.00',$filtered['nodes'][0]['components'][0]['salesPrice']);
    }

    public function testLogoutWithoutActiveSessionOnlyClearsDataWithoutWarnings(): void
    {
        // Konsole/Tests: keine gestartete Sitzung, Ausgabe bereits gesendet.
        $this->assertSame(PHP_SESSION_NONE, session_status());
        $_SESSION = ['user' => ['id' => 'u1', 'role' => 'technician'], 'csrf_token' => 'token'];
        \App\Http\Session::logout();
        $this->assertSame([], $_SESSION);
        $this->assertSame(null, \App\Http\Session::user());
        $this->assertSame(PHP_SESSION_NONE, session_status());
    }

    public function testLogoutDestroysAnActiveSessionOnTheServer(): void
    {
        // Wie eine HTTP-Anfrage: Sitzung vor jeder Ausgabe gestartet (eigener Prozess, eigenes Sitzungsverzeichnis).
        $directory = sys_get_temp_dir() . '/calight-session-' . bin2hex(random_bytes(6));
        mkdir($directory, 0700);
        $code = 'require $argv[1]; ini_set("session.save_path", $argv[2]); ini_set("session.use_strict_mode", "1");'
            . 'set_error_handler(static function (int $l, string $m): bool { fwrite(STDERR, $m); return true; });'
            . 'App\\Http\\Session::start("calight_test", true); $_SESSION["user"] = ["id" => "u1"];'
            . '$id = session_id(); $file = $argv[2] . "/sess_" . $id;'
            . '$before = is_file($file); App\\Http\\Session::logout(); clearstatcache();'
            . 'echo json_encode(["before" => $before, "after" => is_file($file), "status" => session_status(), "data" => $_SESSION]);';
        try {
            $pipes = [];
            $process = proc_open([PHP_BINARY, '-r', $code, dirname(__DIR__, 2) . '/vendor/autoload.php', $directory], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $output = stream_get_contents($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            $this->assertSame('', $errors, 'Keine PHP-Meldungen bei der Abmeldung einer aktiven Sitzung.');
            $this->assertSame(['before' => true, 'after' => false, 'status' => PHP_SESSION_NONE, 'data' => []], json_decode($output, true),
                'Sitzungsdatei serverseitig gelöscht, Sitzung beendet, Daten leer.');
        } finally {
            foreach (glob($directory . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }
}
