<?php
namespace App\Support;

/**
 * Renderizador de Markdown enxuto, sem dependências.
 *
 * Existe para o Manual do sistema (docs/MANUAL.md) virar HTML dentro do
 * SOMASE sem Composer. Cobre o que o manual usa: títulos, parágrafos,
 * listas, tabelas, blocos de citação, código (inline e em bloco), links,
 * negrito, itálico, riscado e linha horizontal.
 *
 * A saída é sempre escapada antes da formatação, então o conteúdo do
 * arquivo não injeta HTML na página.
 */
class Markdown
{
    /** Converte o markdown em HTML. */
    public static function toHtml(string $markdown): string
    {
        $linhas = preg_split('/\R/', str_replace(["\r\n", "\r"], "\n", $markdown));
        $html = [];
        $paragrafo = [];
        $lista = null;          // 'ul' ou 'ol'
        $citacao = [];
        $codigo = null;         // linhas do bloco ```
        $tabela = [];
        $ultimoItem = null;     // posição do <li> aberto, para continuações

        $fecharParagrafo = static function () use (&$paragrafo, &$html): void {
            if ($paragrafo !== []) {
                $html[] = '<p>' . self::inline(implode(' ', $paragrafo)) . '</p>';
                $paragrafo = [];
            }
        };
        $fecharLista = static function () use (&$lista, &$html, &$ultimoItem): void {
            if ($lista !== null) {
                $html[] = "</{$lista}>";
                $lista = null;
            }
            $ultimoItem = null;
        };
        $fecharCitacao = static function () use (&$citacao, &$html): void {
            if ($citacao !== []) {
                $html[] = '<blockquote>' . self::inline(implode(' ', $citacao)) . '</blockquote>';
                $citacao = [];
            }
        };
        $fecharTabela = static function () use (&$tabela, &$html): void {
            if ($tabela === []) {
                return;
            }
            $cabecalho = array_shift($tabela);
            $saida = ['<div class="manual-table"><table><thead><tr>'];
            foreach ($cabecalho as $celula) {
                $saida[] = '<th>' . self::inline($celula) . '</th>';
            }
            $saida[] = '</tr></thead><tbody>';
            foreach ($tabela as $linha) {
                $saida[] = '<tr>';
                foreach ($linha as $celula) {
                    $saida[] = '<td>' . self::inline($celula) . '</td>';
                }
                $saida[] = '</tr>';
            }
            $saida[] = '</tbody></table></div>';
            $html[] = implode('', $saida);
            $tabela = [];
        };
        $fecharTudo = static function () use ($fecharParagrafo, $fecharLista, $fecharCitacao, $fecharTabela): void {
            $fecharParagrafo();
            $fecharLista();
            $fecharCitacao();
            $fecharTabela();
        };

        $total = count($linhas);
        for ($i = 0; $i < $total; $i++) {
            $linha = rtrim($linhas[$i]);

            // bloco de código ```
            if (preg_match('/^```/', $linha)) {
                if ($codigo === null) {
                    $fecharTudo();
                    $codigo = [];
                } else {
                    $html[] = '<pre class="manual-code"><code>' . htmlspecialchars(implode("\n", $codigo), ENT_QUOTES, 'UTF-8') . '</code></pre>';
                    $codigo = null;
                }
                continue;
            }
            if ($codigo !== null) {
                $codigo[] = $linha;
                continue;
            }

            // linha em branco fecha tudo
            if (trim($linha) === '') {
                $fecharTudo();
                continue;
            }

            // tabela: | a | b | seguida de |---|---|
            if (str_contains($linha, '|') && str_starts_with(ltrim($linha), '|')
                && $i + 1 < $total && preg_match('/^\s*\|[\s:\-\|]+\|\s*$/', $linhas[$i + 1])) {
                $fecharParagrafo();
                $fecharLista();
                $fecharCitacao();
                $tabela[] = self::celulas($linha);
                $i++; // pula o separador
                continue;
            }
            if ($tabela !== [] && str_contains($linha, '|')) {
                $tabela[] = self::celulas($linha);
                continue;
            }
            if ($tabela !== []) {
                $fecharTabela();
            }

            // títulos
            if (preg_match('/^(#{1,6})\s+(.*)$/', $linha, $m)) {
                $fecharTudo();
                $nivel = strlen($m[1]);
                $texto = trim($m[2]);
                $id = self::slug($texto);
                $html[] = sprintf('<h%d id="%s">%s</h%d>', $nivel, $id, self::inline($texto), $nivel);
                continue;
            }

            // linha horizontal
            if (preg_match('/^(\-{3,}|\*{3,}|_{3,})$/', trim($linha))) {
                $fecharTudo();
                $html[] = '<hr>';
                continue;
            }

            // citação
            if (preg_match('/^>\s?(.*)$/', $linha, $m)) {
                $fecharParagrafo();
                $fecharLista();
                $citacao[] = $m[1];
                continue;
            }
            $fecharCitacao();

            // listas
            if (preg_match('/^\s*[-*+]\s+(.*)$/', $linha, $m)) {
                $fecharParagrafo();
                if ($lista !== 'ul') {
                    $fecharLista();
                    $html[] = '<ul>';
                    $lista = 'ul';
                }
                $html[] = '<li>' . self::inline($m[1]) . '</li>';
                $ultimoItem = count($html) - 1;
                continue;
            }
            if (preg_match('/^\s*\d+[.)]\s+(.*)$/', $linha, $m)) {
                $fecharParagrafo();
                if ($lista !== 'ol') {
                    $fecharLista();
                    $html[] = '<ol>';
                    $lista = 'ol';
                }
                $html[] = '<li>' . self::inline($m[1]) . '</li>';
                $ultimoItem = count($html) - 1;
                continue;
            }
            // continuação de um item (linha indentada, sem marcador)
            if ($lista !== null && $ultimoItem !== null && preg_match('/^\s{2,}\S/', $linha)) {
                $html[$ultimoItem] = preg_replace(
                    '/<\/li>$/',
                    ' ' . self::inline(trim($linha)) . '</li>',
                    $html[$ultimoItem]
                ) ?? $html[$ultimoItem];
                continue;
            }
            $fecharLista();

            $paragrafo[] = trim($linha);
        }

        if ($codigo !== null) {
            $html[] = '<pre class="manual-code"><code>' . htmlspecialchars(implode("\n", $codigo), ENT_QUOTES, 'UTF-8') . '</code></pre>';
        }
        $fecharTudo();

        return implode("\n", $html);
    }

    /**
     * Índice do manual: títulos de nível 2 e 3.
     * @return array<int,array{nivel:int,texto:string,id:string}>
     */
    public static function toc(string $markdown): array
    {
        $itens = [];
        foreach (preg_split('/\R/', $markdown) as $linha) {
            if (preg_match('/^(#{2,3})\s+(.*)$/', trim($linha), $m)) {
                $texto = trim($m[2]);
                $itens[] = ['nivel' => strlen($m[1]), 'texto' => $texto, 'id' => self::slug($texto)];
            }
        }
        return $itens;
    }

    /** Âncora estável a partir do título (sem acento, minúsculo, com hífen). */
    public static function slug(string $texto): string
    {
        // "3. Lançamentos" vira "lancamentos": o número da seção aparece no
        // título, mas não precisa entrar no link do índice.
        $texto = preg_replace('/^\s*\d+\s*[.)\-–]\s*/u', '', $texto) ?? $texto;
        $semAcento = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $texto);
        $base = $semAcento !== false ? $semAcento : $texto;
        $base = strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $base) ?? '');
        return trim($base, '-') ?: 'secao';
    }

    /** Formatação dentro da linha (negrito, itálico, código e links). */
    public static function inline(string $texto): string
    {
        $html = htmlspecialchars($texto, ENT_QUOTES, 'UTF-8');

        // código inline primeiro, protegido por marcador
        $trechos = [];
        $html = preg_replace_callback('/`([^`]+)`/', static function (array $m) use (&$trechos): string {
            $chave = "\x01" . count($trechos) . "\x02";
            $trechos[$chave] = '<code>' . $m[1] . '</code>';
            return $chave;
        }, $html) ?? $html;

        $html = preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $html) ?? $html;
        $html = preg_replace('/(?<!\*)\*([^*\n]+)\*(?!\*)/', '<em>$1</em>', $html) ?? $html;
        $html = preg_replace('/~~([^~]+)~~/', '<del>$1</del>', $html) ?? $html;
        $html = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', static function (array $m): string {
            $url = $m[2];
            $externo = preg_match('#^https?://#i', $url) === 1;
            return '<a href="' . $url . '"' . ($externo ? ' target="_blank" rel="noopener"' : '') . '>' . $m[1] . '</a>';
        }, $html) ?? $html;

        return strtr($html, $trechos);
    }

    /**
     * Divide uma linha de tabela em células.
     * @return array<int,string>
     */
    private static function celulas(string $linha): array
    {
        $linha = trim($linha);
        $linha = trim($linha, '|');
        return array_map('trim', explode('|', $linha));
    }
}
