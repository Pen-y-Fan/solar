<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class ComposerStyleScriptsTest extends TestCase
{
    public function test_composer_style_scripts_check_and_fix_php_files(): void
    {
        $fixturePath = __DIR__ . '/PintStyleFixture' . bin2hex(random_bytes(6)) . '.php';
        file_put_contents($fixturePath, "<?php\n\n\$value=\"example\";\n");

        try {
            $styleCheck = $this->runComposerScript('cs');

            $styleCheckOutput = $styleCheck->getOutput() . $styleCheck->getErrorOutput();
            $this->assertNotSame(0, $styleCheck->getExitCode(), $styleCheckOutput);
            $this->assertStringContainsString(basename($fixturePath), $styleCheckOutput);

            $styleFix = $this->runComposerScript('cs-fix');

            $this->assertTrue($styleFix->isSuccessful(), $styleFix->getOutput() . $styleFix->getErrorOutput());
            $fixtureContents = file_get_contents($fixturePath);
            $this->assertNotFalse($fixtureContents);
            $this->assertStringContainsString('$value =', $fixtureContents);

            $styleCheck = $this->runComposerScript('cs');

            $this->assertTrue($styleCheck->isSuccessful(), $styleCheck->getOutput() . $styleCheck->getErrorOutput());
        } finally {
            unlink($fixturePath);
        }
    }

    private function runComposerScript(string $script): Process
    {
        $process = new Process(['composer', $script], dirname(__DIR__, 2));
        $process->run();

        return $process;
    }
}
