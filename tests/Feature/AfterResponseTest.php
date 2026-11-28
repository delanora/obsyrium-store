<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\TestCase;

/**
 * `AfterResponse` num processo próprio: a tarefa roda depois do corpo, sem
 * segurar a resposta, e uma falha nela não muda a saída nem o código de saída.
 */
final class AfterResponseTest extends TestCase
{
    private string $arquivo = '';

    protected function tearDown(): void
    {
        if ($this->arquivo !== '' && is_file($this->arquivo)) {
            @unlink($this->arquivo);
        }

        $this->arquivo = '';

        parent::tearDown();
    }

    public function testTaskRunsAfterTheResponseBody(): void
    {
        $this->arquivo = (string) tempnam(sys_get_temp_dir(), 'obsyrium-tarefa-');
        @unlink($this->arquivo);

        $resultado = $this->runScript(sprintf(
            "require %s;\n"
            . "App\\Support\\AfterResponse::run(function () { file_put_contents(%s, 'tarefa'); });\n"
            . "echo 'corpo';\n",
            var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true),
            var_export($this->arquivo, true)
        ));

        $this->assertSame(0, $resultado['status']);
        $this->assertSame('corpo', $resultado['stdout']);
        $this->assertSame('tarefa', (string) file_get_contents($this->arquivo));
    }

    public function testFailingTaskDoesNotBreakTheResponse(): void
    {
        $this->arquivo = (string) tempnam(sys_get_temp_dir(), 'obsyrium-tarefa-');
        @unlink($this->arquivo);

        $resultado = $this->runScript(sprintf(
            "require %s;\n"
            . "App\\Support\\AfterResponse::run(function () { throw new RuntimeException('falha na tarefa'); });\n"
            . "echo 'corpo';\n",
            var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true)
        ));

        $this->assertSame(0, $resultado['status']);
        $this->assertSame('corpo', $resultado['stdout']);
        $this->assertStringContainsString('[after-response] falha na tarefa', $resultado['stderr']);
    }

    /**
     * @return array{status: int, stdout: string, stderr: string}
     */
    private function runScript(string $codigo): array
    {
        $processo = proc_open(
            [PHP_BINARY, '-r', $codigo],
            [
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $tubos,
            dirname(__DIR__, 2)
        );

        $this->assertIsResource($processo, 'Não foi possível rodar o script de teste.');

        $saida = (string) stream_get_contents($tubos[1]);
        $erros = (string) stream_get_contents($tubos[2]);

        fclose($tubos[1]);
        fclose($tubos[2]);

        $status = proc_close($processo);

        return ['status' => $status, 'stdout' => $saida, 'stderr' => $erros];
    }
}
