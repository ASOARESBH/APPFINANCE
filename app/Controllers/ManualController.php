<?php
namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Schema;
use App\Support\Markdown;

/**
 * Manual do sistema: lê docs/MANUAL.md e mostra dentro do app.
 *
 * O conteúdo é um único arquivo markdown versionado junto com o código, para
 * que cada funcionalidade nova atualize a documentação na mesma entrega.
 */
class ManualController extends Controller
{
    public function index(): void
    {
        $arquivo = dirname(__DIR__, 2) . '/docs/MANUAL.md';
        $markdown = is_file($arquivo)
            ? (string) file_get_contents($arquivo)
            : "# Manual do SOMASE\n\nO arquivo `docs/MANUAL.md` não foi encontrado nesta instalação.";

        $usuario = Auth::user();
        $primeiroNome = explode(' ', trim((string) ($usuario->name ?? '')))[0] ?? '';

        $this->view('manual/index', [
            'title'      => 'Manual do sistema',
            'html'       => Markdown::toHtml($markdown),
            'toc'        => Markdown::toc($markdown),
            'atualizado' => is_file($arquivo) ? date('d/m/Y', (int) filemtime($arquivo)) : null,
            'versao'     => Schema::version(),
            'primeiroNome' => $primeiroNome,
            'csrf'       => $this->csrfToken(),
        ]);
    }
}
