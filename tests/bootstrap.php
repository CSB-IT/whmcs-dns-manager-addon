<?php
/** What the module needs of WHMCS, for the tests, and a small test runner. */

namespace {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }
    if (!is_file(__DIR__ . '/vendor/autoload.php')) {
        fwrite(STDERR, "Run first: composer install -d tests\n");
        exit(2);
    }

    define('WHMCS', true);
    error_reporting(E_ALL);
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        if (str_contains($file, '/vendor/')) {
            return true;
        }
        throw new \ErrorException($message, 0, $level, $file, $line);
    });
    require __DIR__ . '/vendor/autoload.php';
    require __DIR__ . '/../lib/autoload.php';
    require __DIR__ . '/MemoryBackend.php';
    require __DIR__ . '/FakeCloudflare.php';

    function logActivity($message, $clientId = 0): void
    {
        $GLOBALS['activity'][] = $message;
    }

    function encrypt($text): string
    {
        return 'enc:' . base64_encode($text);
    }

    function decrypt($text): string
    {
        return str_starts_with($text, 'enc:') ? base64_decode(substr($text, 4)) : '';
    }

    function add_hook($name, $priority, $function): void
    {
        $GLOBALS['hooks'][$name][] = $function;
    }

    function generate_token(): string
    {
        return '<input type="hidden" name="token" value="whmcs">';
    }

    final class Lang
    {
        public static string $name = 'english';

        public static function getName(): string
        {
            return self::$name;
        }
    }

    final class Menu
    {
        /** @var array<string, ?object> */
        public static array $context = [];

        public static function context(string $name): ?object
        {
            return self::$context[$name] ?? null;
        }
    }

    $checks = $failures = 0;

    function check(string $what, mixed $expected, mixed $actual): void
    {
        global $checks, $failures;
        $checks++;
        if ($expected !== $actual) {
            $failures++;
            echo "  FAILED: $what\n    expected " . var_export($expected, true) . "\n    got      " . var_export($actual, true) . "\n";
        }
    }

    /** @param string $expected an exception class, or the reason code of a ValidationException */
    function fails(string $what, string $expected, callable $body): void
    {
        try {
            $body();
            check($what, $expected, 'no exception');
        } catch (\DnsManager\Exception\ValidationException $e) {
            check($what, $expected, $e->reason);
        } catch (\DnsManager\Exception\DnsException $e) {
            check($what, $expected, $e::class);
        }
    }

    function test(string $name, callable $body): void
    {
        global $failures;
        echo $name . "\n";
        try {
            $body();
        } catch (\Throwable $e) {
            $failures++;
            echo '  FAILED: ' . $e::class . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n";
        }
    }

    function finish(): never
    {
        global $checks, $failures;
        echo $failures ? "\n$failures of $checks checks FAILED\n" : "\nOK, $checks checks\n";
        exit($failures ? 1 : 0);
    }

    /** The WHMCS tables the module reads, and its own. */
    function database(array $connection): void
    {
        $capsule = new \WHMCS\Database\Capsule();
        $capsule->addConnection($connection);
        $capsule->setAsGlobal();
        $schema = \WHMCS\Database\Capsule::schema();
        $schema->create('tbladdonmodules', static function ($t): void {
            $t->increments('id');
            $t->string('module');
            $t->string('setting');
            $t->string('value');
        });
        $schema->create('tbldomains', static function ($t): void {
            $t->increments('id');
            $t->integer('userid');
            $t->string('domain');
            $t->string('status');
            $t->boolean('dnsmanagement')->default(false);
        });
        $schema->create('tblhosting', static function ($t): void {
            $t->increments('id');
            $t->integer('userid');
            $t->string('domain');
            $t->string('domainstatus');
            $t->integer('packageid')->default(0);
            $t->integer('server')->default(0);
            $t->string('dedicatedip')->default('');
        });
        $schema->create('tbldomainpricing', static function ($t): void {
            $t->increments('id');
            $t->string('extension');
        });
        $schema->create('tblservers', static function ($t): void {
            $t->increments('id');
            $t->string('ipaddress');
        });
        $schema->create('tblproducts', static function ($t): void {
            $t->increments('id');
            $t->string('name');
        });
        $schema->create('tblclients', static function ($t): void {
            $t->increments('id');
            $t->string('firstname')->default('');
            $t->string('lastname')->default('');
            $t->string('companyname')->default('');
        });
        $schema->create('tblusers_clients', static function ($t): void {
            $t->increments('id');
            $t->integer('auth_user_id');
            $t->integer('client_id');
            $t->boolean('owner')->default(false);
            $t->text('permissions')->nullable();
        });
        \DnsManager\Schema::install();
    }
}

namespace WHMCS\Authentication {
    final class CurrentUser
    {
        public static ?int $user = null;
        public static ?int $client = null;
        public static bool $masquerading = false;

        public function user(): ?object
        {
            return self::$user === null ? null : (object) ['id' => self::$user];
        }

        public function client(): ?object
        {
            return self::$client === null ? null : (object) ['id' => self::$client];
        }

        public function isMasqueradingAdmin(): bool
        {
            return self::$masquerading;
        }
    }
}

namespace WHMCS\View\Menu {
    final class Item
    {
        public array $children = [];
        public bool $disabled = false;

        public function isDisabled(): bool
        {
            return $this->disabled;
        }

        public function getChild(string $name): ?self
        {
            return $this->children[$name] ?? null;
        }

        public function addChild(string $name, array $options = []): self
        {
            $this->children[$name] = new self();
            $this->children[$name]->children = $options;

            return $this;
        }
    }
}

namespace WHMCS\Database {
    class Capsule extends \Illuminate\Database\Capsule\Manager
    {
    }
}
