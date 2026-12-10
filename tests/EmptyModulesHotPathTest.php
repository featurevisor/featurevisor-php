<?php

use Featurevisor\ModulesManager;
use PHPUnit\Framework\TestCase;

final class EmptyModulesHotPathTest extends TestCase
{
    public function testAModuleWithoutHooksLeavesTheHotPathAsItIs(): void
    {
        $manager = new ModulesManager();
        $options = ['type' => 'flag', 'featureKey' => 'root', '__featurevisorPrivate' => new stdClass()];
        $evaluation = ['type' => 'flag', 'enabled' => true];
        $manager->add(['name' => 'package', 'setup' => static function (): void {}]);
        // The options come back as given, private state included, as with no module at all.
        self::assertSame($options, $manager->runBeforeEvaluationModules($options));
        self::assertSame($evaluation, $manager->runAfterEvaluationModules($evaluation, $options));
    }

    public function testEveryPrivateOptionTheSdkUsesIsHiddenFromModules(): void
    {
        $root = dirname(__DIR__);
        $used = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/src', FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') continue;
            preg_match_all('/__featurevisor[A-Za-z]+/', (string) file_get_contents($file->getPathname()), $found);
            foreach ($found[0] as $key) $used[$key] = true;
        }
        preg_match_all('/__featurevisor[A-Za-z]+/', (string) file_get_contents($root.'/featurevisor'), $found);
        foreach ($found[0] as $key) $used[$key] = true;
        $private = (new ReflectionClassConstant(ModulesManager::class, 'PRIVATE_OPTIONS'))->getValue();

        self::assertNotEmpty($used);
        self::assertSame([], array_keys(array_diff_key($used, $private)));
    }

    public function testEmptyManagerPreservesOptionsAndLaterModulesStillHidePrivateState(): void
    {
        $manager = new ModulesManager();
        // One of the SDK's private options, which modules never see.
        $options = ['type' => 'flag', 'featureKey' => 'root', '__featurevisorGeneration' => static fn(): int => 1];
        $evaluation = ['type' => 'flag', 'enabled' => true];
        self::assertSame($options, $manager->runBeforeEvaluationModules($options));
        self::assertSame($evaluation, $manager->runAfterEvaluationModules($evaluation, $options));
        $seen = [];
        $remove = $manager->add([
            'beforeEvaluation' => static function (array $visible) use (&$seen): array {
                $seen[] = $visible;
                return $visible;
            },
            'afterEvaluation' => static function (array $result, array $visible) use (&$seen): array {
                $seen[] = $visible;
                return $result;
            },
        ]);
        self::assertSame($options, $manager->runBeforeEvaluationModules($options));
        self::assertSame($evaluation, $manager->runAfterEvaluationModules($evaluation, $options));
        self::assertCount(2, $seen);
        foreach ($seen as $visible) self::assertArrayNotHasKey('__featurevisorGeneration', $visible);
        $remove();
        self::assertSame($options, $manager->runBeforeEvaluationModules($options));
        self::assertSame($evaluation, $manager->runAfterEvaluationModules($evaluation, $options));
    }
}
