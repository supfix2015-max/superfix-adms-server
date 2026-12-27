<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** In-memory databases only; no SQL Server is contacted. */
final class DeviceMonitorTest extends TestCase
{
    private const KEY = 'test-monitor-key-0123456789-abcdefghij';

    protected function setUp(): void
    {
        parent::setUp();
        $memory = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];
        config()->set('database.default', 'sqlite');
        config()->set(['database.connections.sqlite' => $memory, 'database.connections.sqlsrv' => $memory, 'database.connections.legacy_sqlsrv' => $memory]);
        config()->set('cache.stores.file', ['driver' => 'array']);
        config()->set('zkteco.monitor_key', self::KEY);
        config()->set('adms_instance.role', 'dual');

        Schema::create('devices', function ($t): void {
            $t->id();
            foreach (['name', 'serial_number', 'sn', 'status', 'api_token', 'ip_address'] as $c) $t->string($c)->nullable();
            foreach (['last_seen', 'last_heartbeat', 'deleted_at', 'created_at', 'updated_at'] as $c) $t->timestamp($c)->nullable();
        });
        DB::connection('legacy_sqlsrv')->statement("ATTACH ':memory:' AS dbo");
        DB::connection('legacy_sqlsrv')->statement('CREATE TABLE dbo.Device (DeviceSerialNumber text, DeviceAliasName text, DeviceName text)');
        DB::connection('legacy_sqlsrv')->table('dbo.Device')->insert(['DeviceSerialNumber' => 'A1 ', 'DeviceAliasName' => 'Hili', 'DeviceName' => 'x']);
        DB::connection('sqlsrv')->statement("ATTACH ':memory:' AS adms");
        DB::connection('sqlsrv')->statement('CREATE TABLE adms.device_registry (serial text, state text)');
        DB::connection('sqlsrv')->table('adms.device_registry')->insert(['serial' => 'P1', 'state' => 'paused']);
        Cache::store('file')->put('terminal-registry-v1', true, 600);

        $add = fn (string $sn, string $name, $seen, string $status = 'active', $deleted = null) => DB::table('devices')->insert(['name' => $name, 'serial_number' => $sn,
            'sn' => $sn, 'status' => $status, 'last_seen' => $seen, 'api_token' => 'secret-token', 'ip_address' => '10.1.2.3', 'deleted_at' => $deleted]);
        $add('A1', 'old name', now()->subMinutes(25));
        $add('B1', 'Sharjah', now());
        $add('P1', 'Paused', now()->subHours(5));
        $add('OLD', 'Replaced', now()->subDays(40));
        $add('NEW', 'Never', null);
        $add('OFF', 'Inactive', now()->subHour(), 'inactive');
        $add('DEL', 'Deleted', now()->subHour(), 'active', now());
    }

    private function read(?string $key, string $host = 'https://at2.superfix.ae')
    {
        return $this->getJson($host.'/api/monitor/devices', $key === null ? [] : ['X-Monitor-Key' => $key]);
    }

    public function test_it_reports_last_contact_and_nothing_private(): void
    {
        $r = $this->read(self::KEY)->assertOk();
        $this->assertSame([['A1', 'Hili', 25], ['B1', 'Sharjah', 0]],
            array_map(fn ($d) => [$d['serial'], $d['name'], $d['minutes_silent']], $r->json('devices')));
        $this->assertSame(['serial', 'name', 'last_seen', 'minutes_silent'], array_keys($r->json('devices.0')));
        $this->assertStringNotContainsString('secret-token', $r->getContent());
        $this->assertStringNotContainsString('10.1.2.3', $r->getContent());
    }

    public function test_wrong_or_missing_key_is_refused(): void
    {
        $this->read(null)->assertStatus(401);
        $this->read('wrong')->assertStatus(401);
    }

    public function test_it_is_off_without_a_long_key(): void
    {
        foreach (['', 'short'] as $key) {
            config()->set('zkteco.monitor_key', $key);
            $this->read($key)->assertStatus(404);
        }
    }

    public function test_it_is_not_served_on_the_device_host(): void
    {
        $this->read(self::KEY, 'http://at1.superfix.ae')->assertStatus(404);
    }

    public function test_missing_name_source_does_not_hide_an_offline_terminal(): void
    {
        DB::connection('legacy_sqlsrv')->statement('DROP TABLE dbo.Device');
        $this->assertSame('old name', $this->read(self::KEY)->assertOk()->json('devices.0.name'));
    }
}
