<?php
use App\Services\AttendancePush\Channel;
use App\Services\AttendancePush\VendorSession;

require_once __DIR__.'/../app/Services/AttendancePush/VendorSession.php';
require_once __DIR__.'/../app/Services/AttendancePush/Channel.php';

(function () {
    $count = 0;
    $check = static function (bool $ok) use (&$count) {
        if (!$ok) throw new LogicException('PUSH check failed at '.($count + 1));
        ++$count;
    };
    $denied = static function (callable $fn) use ($check) {
        try { $fn(); } catch (RuntimeException $e) {
            $check($e->getMessage() === 'PUSH session rejected' && !$e->getPrevious());
            return;
        }
        $check(false);
    };
    // Fixed synthetic messages test control flow only. No cryptography or network.
    $vendor = static fn () => new class implements VendorSession {
        public bool $trusted = false;
        public bool $closed = false;
        public bool $used = false;
        public bool $plain = false;
        public string $supported = '2.4.0';
        public function supports(string $serial, string $version): bool { return $version === $this->supported; }
        public function begin(string $serial, string $version, string $publicKey): string {
            if ($publicKey !== 'a+b=') throw new RuntimeException('private vendor detail');
            return 'public';
        }
        public function finish(string $factors): string { return $factors === 'sample' ? 'reply' : ''; }
        public function verifiedFor(string $serial, string $version): bool { return $this->trusted && !$this->closed; }
        public function open(string $endpoint, string $packet): string {
            if ($this->used || $packet !== 'packet') throw new RuntimeException('invalid');
            $this->used = true;
            return 'request';
        }
        public function seal(string $endpoint, string $plaintext): string { return $this->plain ? $plaintext : 'wrapped'; }
        public function close(): void { $this->closed = true; }
    };
    $start = static fn ($sdk) => Channel::start('TEST', ['TEST'], $sdk);
    $check($start(null) === null);
    $check(Channel::start('OTHER', ['TEST'], $vendor()) === null);
    foreach (['2.2.14', '', '2.5.0', "2.4.1\r\nExtra=1"] as $v) {
        $sdk = $vendor();
        $channel = $start($sdk);
        $denied(fn () => $channel->negotiate($v));
        $check($sdk->closed);
    }
    $sdk = $vendor();
    $denied(fn () => $start($sdk)->negotiate('2.4.1'));
    $check($sdk->closed);
    $sdk = $vendor();
    $sdk->supported = '2.4.1';
    $check($start($sdk)->negotiate('2.4.1') === "PushProtVer=2.4.1\r\n");
    $denied(fn () => $start($sdk)->negotiate('2.4.0'));
    foreach (['', 'PublicKey=', 'PublicKey=bad', "PublicKey=a+b=\r\nX", 'PublicKey=a+b=&x=1', 'PublicKey='.str_repeat('a',16385)] as $bad) {
        $ch = $start($vendor());
        $ch->negotiate('2.4.0');
        $denied(fn () => $ch->exchange('TEST','publickey',$bad));
    }
    $ch = $start($vendor());
    $ch->negotiate('2.4.0');
    $denied(fn () => $ch->exchange('TEST','factors','Factors=sample'));
    $denied(fn () => $ch->exchange('TEST','publickey','PublicKey=a+b='));
    $calls = 0;
    $handler = static function ($request) use (&$calls) { ++$calls; return 'response'; };
    foreach (['unverified','wrong-device','bad-packet','wrong-route','plain','success'] as $mode) {
        $sdk = $vendor();
        $ch = $start($sdk);
        $check($ch->negotiate('2.4.0') === "PushProtVer=2.4.0\r\n");
        $check($ch->exchange('TEST','publickey',"PublicKey=a+b=\r\n") === 'PublicKey=public');
        $check($ch->exchange('TEST','factors','Factors=sample') === 'Factors=reply');
        $sdk->trusted = $mode !== 'unverified';
        $sdk->plain = $mode === 'plain';
        $calls = 0;
        $send = fn () => $ch->handle($mode === 'wrong-device' ? 'OTHER' : 'TEST',
            $mode === 'wrong-route' ? '/admin' : '/iclock/getrequest',
            $mode === 'bad-packet' ? 'invalid' : 'packet', $handler);
        if ($mode === 'success') $check($send() === 'wrapped');
        $denied($send);
        $check($sdk->closed && $calls === (in_array($mode, ['plain','success'], true) ? 1 : 0));
    }
    echo "$count offline PUSH checks passed.\n";
})();
