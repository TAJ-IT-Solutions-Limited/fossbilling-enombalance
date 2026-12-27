<?php

declare(strict_types=1);

namespace FOSSBilling {
    require_once __DIR__ . '/fixtures/FossBilling.php';

    if (!class_exists(InformationException::class)) {
        class InformationException extends Exception
        {
            public function __construct(string $message = '', ?array $variables = null, int $code = 0)
            {
                parent::__construct($variables ? strtr($message, $variables) : $message, $code);
            }
        }
    }
}

namespace FOSSBilling\Api {
    if (!class_exists(AbstractApi::class)) {
        /** The parts of FOSSBilling 0.8.9 AbstractApi that the module API uses. */
        abstract class AbstractApi
        {
            protected ?\Pimple\Container $di = null;
            protected mixed $service = null;
            protected mixed $identity = null;

            public function setDi(\Pimple\Container $di): void
            {
                $this->di = $di;
            }

            public function getDi(): ?\Pimple\Container
            {
                return $this->di;
            }

            public function setService($service): void
            {
                $this->service = $service;
            }

            public function getService()
            {
                return $this->service;
            }

            public function setIdentity($identity): void
            {
                $this->identity = $identity;
            }

            public function getIdentity()
            {
                return $this->identity;
            }

            protected function checkPermissions(string $module, ?string $key = null, mixed $constraint = null): void
            {
                $this->getDi()['mod_service']('Staff')->checkPermissionsAndThrowException($module, $key, $constraint, $this->identity);
            }
        }
    }
}

namespace {
    if (!function_exists('__trans')) {
        function __trans(string $msgid, ?array $values = null): string
        {
            $text = \Box\Mod\Enombalance\Tests\Catalogue::$entries[$msgid] ?? $msgid;

            return $values ? strtr($text, $values) : $text;
        }
    }
}

namespace Box\Mod\Enombalance\Tests {
    final class Catalogue
    {
        /** @var array<string, string> */
        public static array $entries = [];

        /**
         * @return array<string, string>
         */
        public static function load(string $po): array
        {
            return self::parse((string) file_get_contents($po));
        }

        /**
         * Accepts LF and CRLF files, as a Windows checkout produces either.
         *
         * @return array<string, string>
         */
        public static function parse(string $text): array
        {
            $text = str_replace(["\r\n", "\r"], "\n", $text);
            preg_match_all('/^msgid "(.*)"\n^msgstr "(.*)"$/m', $text, $m, PREG_SET_ORDER);
            $entries = [];
            foreach ($m as [, $id, $str]) {
                if ($id !== '') {
                    $entries[stripcslashes($id)] = stripcslashes($str);
                }
            }

            return $entries;
        }
    }

    /**
     * FOSSBilling 0.8.9 Staff::hasPermission for a staff member who is not a super administrator,
     * and Extension::getSpecificModulePermissions for the metadata.
     */
    final class StaffGroup
    {
        /** @var list<string> */
        public array $checks = [];

        /** @param array<string, array<string, bool>> $permissions */
        public function __construct(private array $permissions)
        {
        }

        public static function metadata(object $service): array
        {
            $permissions = $service->getModulePermissions();
            if (isset($permissions['hide_permissions']) && !$permissions['hide_permissions']) {
                unset($permissions['hide_permissions']);
            }
            if (isset($permissions['manage_settings'])) {
                $permissions['manage_settings'] = [
                    'type' => 'bool',
                    'display_name' => __trans('Manage settings'),
                    'description' => __trans('Allows the staff member to edit settings for this module.'),
                ];
            }

            return $permissions;
        }

        public function hasPermission(?object $member, string $module, ?string $key = null, mixed $constraint = null): bool
        {
            $mine = $this->permissions[$module] ?? null;
            if (!is_array($mine) || !($mine['access'] ?? false)) {
                return false;
            }
            if ($key === null) {
                return true;
            }
            if (!array_key_exists($key, $mine)) {
                return false;
            }

            return $constraint !== null ? $mine[$key] === $constraint : (bool) $mine[$key];
        }

        public function checkPermissionsAndThrowException(string $module, ?string $key = null, mixed $constraint = null, ?object $member = null): void
        {
            $this->checks[] = $key ?? '';
            if (!$this->hasPermission($member, $module, $key, $constraint)) {
                $required = $key === null ? $module : "{$module}.{$key}";

                throw new \FOSSBilling\InformationException("You need the \"{$required}\" permission to perform this action", [], 403);
            }
        }
    }
}

namespace Box\Mod\Enombalance {
    use Box\Mod\Enombalance\Tests\Catalogue;
    use Box\Mod\Enombalance\Tests\StaffGroup;
    use PHPUnit\Framework\TestCase;

    final class PermissionsTest extends TestCase
    {
        protected function tearDown(): void
        {
            Catalogue::$entries = [];
        }

        public function testTheStaffGroupEditorShowsBothPermissionsUnderStrictTwig(): void
        {
            $html = self::renderGroupEditor([]);

            self::assertStringContainsString('name="permissions[enombalance][access]"', $html);
            self::assertStringContainsString('name="permissions[enombalance][manage]"', $html);
            self::assertStringContainsString('View Enom balance and prices', $html);
            self::assertStringContainsString('data-bs-title="Allows the staff member to see the Enom balance card', $html);
            self::assertStringContainsString('name="permissions[enombalance][manage_settings]"', $html);
        }

        public function testNoPermissionIsGrantedByDefault(): void
        {
            $html = self::renderGroupEditor([]);

            self::assertStringNotContainsString('checked', $html);
            $metadata = StaffGroup::metadata(new Service());
            self::assertSame(['manage', 'manage_settings'], array_keys($metadata));
            foreach ($metadata as $name => $permission) {
                self::assertSame('bool', $permission['type'], $name);
                self::assertArrayNotHasKey('default', $permission, $name);
            }
        }

        public function testTheGroupEditorKeepsAGrantedPermissionTicked(): void
        {
            $html = self::renderGroupEditor(['enombalance' => ['access' => true, 'manage' => true]]);

            self::assertMatchesRegularExpression('/name="permissions\[enombalance\]\[manage\]" value="1" checked/', $html);
            self::assertDoesNotMatchRegularExpression('/name="permissions\[enombalance\]\[manage_settings\]" value="1" checked/', $html);
        }

        public function testThePermissionNamesAreArabicOnAnArabicSite(): void
        {
            Catalogue::$entries = Catalogue::load(dirname(__DIR__) . '/src/locale/ar_SA.po');
            $metadata = StaffGroup::metadata(new Service());

            self::assertSame('عرض رصيد Enom والأسعار', $metadata['manage']['display_name']);
            self::assertStringStartsWith('يسمح للموظف', $metadata['manage']['description']);
            $html = self::renderGroupEditor([]);
            self::assertStringContainsString('عرض رصيد Enom والأسعار', $html);
        }

        public function testTheCatalogueReadsLfAndCrlfTheSame(): void
        {
            $lf = (string) file_get_contents(dirname(__DIR__) . '/src/locale/ar_SA.po');
            $lf = str_replace("\r\n", "\n", $lf);
            $crlf = str_replace("\n", "\r\n", $lf);
            $fromLf = Catalogue::parse($lf);

            self::assertNotSame([], $fromLf);
            self::assertSame($fromLf, Catalogue::parse($crlf));
        }

        /**
         * @return iterable<string, array{0: array<string, bool>, 1: list<string>}>
         */
        public static function grants(): iterable
        {
            $reads = ['card', 'refresh', 'settings', 'pricing_settings', 'pricing_preview', 'pricing_apply', 'pricing_audit', 'free_tlds_settings', 'free_tlds_recalculate'];
            $writes = ['update_settings', 'pricing_update_settings', 'free_tlds_update_settings'];

            yield 'no module access' => [[], []];
            yield 'module access only' => [['access' => true], []];
            yield 'manage without module access' => [['access' => false, 'manage' => true, 'manage_settings' => true], []];
            yield 'manage' => [['access' => true, 'manage' => true], $reads];
            yield 'manage_settings only' => [['access' => true, 'manage_settings' => true], []];
            yield 'manage and manage_settings' => [['access' => true, 'manage' => true, 'manage_settings' => true], [...$reads, ...$writes]];
        }

        /**
         * @dataProvider grants
         *
         * @param array<string, bool> $grant
         * @param list<string>        $allowed
         */
        #[\PHPUnit\Framework\Attributes\DataProvider('grants')]
        public function testEachEndpointNeedsItsPermission(array $grant, array $allowed): void
        {
            $endpoints = ['card', 'refresh', 'settings', 'update_settings', 'pricing_settings', 'pricing_update_settings', 'pricing_preview', 'pricing_apply', 'pricing_audit', 'free_tlds_settings', 'free_tlds_update_settings', 'free_tlds_recalculate'];
            $permitted = [];
            foreach ($endpoints as $endpoint) {
                [$api, $service, $saved] = self::api($grant === [] ? [] : ['enombalance' => $grant]);
                try {
                    $api->{$endpoint}(['low_balance_threshold' => '500', 'blocklist_extra' => '', 'fingerprint' => 'f', 'confirm' => []]);
                    $permitted[] = $endpoint;
                } catch (\FOSSBilling\InformationException $e) {
                    self::assertSame(403, $e->getCode(), $endpoint);
                    self::assertSame([], $service->calls, $endpoint . ' reached the service');
                    self::assertSame([], $saved->config, $endpoint . ' saved settings');
                }
            }

            sort($allowed);
            sort($permitted);
            self::assertSame($allowed, $permitted);
        }

        /**
         * @param array<string, array<string, bool>> $permissions
         * @return array{0: Api\Admin, 1: object, 2: object}
         */
        private static function api(array $permissions): array
        {
            $service = new class {
                /** @var list<string> */
                public array $calls = [];

                public function __call(string $name, array $args): array
                {
                    $this->calls[] = $name;

                    return [];
                }
            };
            $extension = new class {
                /** @var array<string, mixed> */
                public array $config = [];

                public function setConfig(array $config): void
                {
                    $this->config = $config;
                }
            };
            $staff = new StaffGroup($permissions);
            $token = 'csrf-test-token';
            $di = new \Pimple\Container();
            $di['mod_config'] = static fn (): array => [];
            $di['mod_service'] = static fn (string $name): object => match (strtolower($name)) {
                'staff' => $staff,
                'extension' => $extension,
            };
            $di['session'] = new class($token) {
                public function __construct(private string $token)
                {
                }

                public function get(string $key): ?string
                {
                    return $key === 'csrf_token' ? $this->token : null;
                }
            };
            $di['request'] = new class($token) {
                public object $request;
                public object $headers;

                public function __construct(string $token)
                {
                    $this->request = new class($token) {
                        public function __construct(private string $token)
                        {
                        }

                        public function get(string $key): ?string
                        {
                            return $key === 'CSRFToken' ? $this->token : null;
                        }
                    };
                    $this->headers = new class {
                        public function get(string $key): ?string
                        {
                            return null;
                        }
                    };
                }

                public function getContent(): string
                {
                    return '';
                }
            };
            $api = new Api\Admin();
            $api->setDi($di);
            $api->setService($service);
            $api->setIdentity((object) ['id' => 7]);

            return [$api, $service, $extension];
        }

        /**
         * @param array<string, array<string, bool>> $granted
         */
        private static function renderGroupEditor(array $granted): string
        {
            $twig = new \Twig\Environment(new \Twig\Loader\FilesystemLoader(__DIR__ . '/fixtures'), ['strict_variables' => true, 'cache' => false]);
            $twig->addFilter(new \Twig\TwigFilter('trans', static fn (string $s): string => __trans($s)));

            return $twig->render('staff_group_permissions.html.twig', [
                'modules' => ['enombalance' => ['permissions' => StaffGroup::metadata(new Service())]],
                'group' => ['permissions' => $granted],
            ]);
        }
    }
}
