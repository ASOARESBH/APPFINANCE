<?php
namespace App\Controllers;

use App\Core\Auth;
use App\Core\Audit\AuditLogger;
use App\Core\Controller;
use App\Core\Diagnostics;
use App\Core\Logger;
use App\Models\Account;
use App\Models\InvestmentType;
use App\Support\FinanceInput;
use Throwable;

class AccountController extends Controller
{
    private function userId(): int { return (int) Auth::user()->id; }

    public function index(): void
    {
        $model  = new Account();
        $contas = $model->forUser($this->userId());
        Logger::debug('conta.listagem', ['user_id' => $this->userId(), 'total' => count($contas)]);
        $this->view('accounts/index', [
            'title'    => 'Contas',
            'accounts' => $contas,
            'groups'   => $model->groupedForUser($this->userId()),
        ]);
    }

    public function create(): void
    {
        $model = new Account();
        $paiId = (int) ($_GET['pai'] ?? 0);
        $pai   = $paiId > 0 ? $model->findForUser($paiId, $this->userId()) : null;
        $tipo  = (string) ($_GET['tipo'] ?? '');
        $tipo  = in_array($tipo, Account::TYPES, true) ? $tipo : null;
        $rotulos = [
            'checking' => 'CORRENTE', 'savings' => 'POUPANÇA', 'investment' => 'INVESTIMENTO',
            'cash' => 'CARTEIRA', 'other' => 'OUTROS', 'credit_card' => 'CARTÃO DE CRÉDITO',
        ];
        $sugestao = null;
        if ($pai && $tipo) {
            $base = trim((string) ($pai->bank_name ?: $pai->name));
            $sugestao = mb_strtoupper($base . ' ' . $rotulos[$tipo]);
        }
        $this->view('accounts/form', [
            'title' => 'Nova conta', 'account' => null,
            'investmentTypes' => (new InvestmentType())->forUser($this->userId(), true),
            'parentOptions'   => $model->primaryForUser($this->userId()),
            'parentSelected'  => $pai && empty($pai->parent_id) ? (int) $pai->id : null,
            'parentAccount'   => $pai,
            'childrenCount'   => 0,
            'typeSelected'    => $tipo,
            'suggestedName'   => $sugestao,
            'cardBrands'      => Account::CARD_BRANDS,
        ]);
    }

    public function store(): void
    {
        $codigo = Diagnostics::inicio('conta.cadastro', [
            'user_id' => $this->userId(), 'payload' => Diagnostics::payload($_POST),
        ]);
        try {
            $data = $this->input($_POST, true);
            $id = (new Account())->create($this->userId(), $data);
            AuditLogger::log('create', 'account', $id, ['account_type' => $data['account_type']]);
            $total = count((new Account())->forUser($this->userId()));
            Diagnostics::sucesso('conta.cadastro', $codigo, [
                'user_id' => $this->userId(), 'account_id' => $id,
                'parent_id' => $data['parent_id'] ?? null, 'contas_do_usuario' => $total,
            ]);
            $this->flash('success', !empty($data['parent_id']) ? 'Modalidade vinculada à conta principal.' : 'Conta cadastrada.');
        } catch (Throwable $e) {
            Diagnostics::falha('conta.cadastro', $codigo, $e, [
                'user_id' => $this->userId(), 'payload' => Diagnostics::payload($_POST),
            ]);
            $this->flash('error', Diagnostics::mensagem($e, $codigo, 'Não foi possível cadastrar a conta.'));
        }
        $this->redirect('/contas');
    }

    public function edit(string $id): void
    {
        $model   = new Account();
        $account = $model->findForUser(FinanceInput::intId($id, 'Conta', true), $this->userId());
        if (!$account) { $this->flash('error', 'Conta não encontrada.'); $this->redirect('/contas'); }
        $this->view('accounts/form', [
            'title' => 'Editar conta', 'account' => $account,
            'investmentTypes' => (new InvestmentType())->forUser($this->userId(), true),
            'parentOptions'   => array_values(array_filter(
                $model->primaryForUser($this->userId()),
                static fn(object $conta): bool => (int) $conta->id !== (int) $account->id
            )),
            'parentSelected'  => (int) ($account->parent_id ?? 0) ?: null,
            'parentAccount'   => !empty($account->parent_id) ? $model->findForUser((int) $account->parent_id, $this->userId()) : null,
            'childrenCount'   => $model->countChildren((int) $account->id, $this->userId()),
            'cardBrands'      => Account::CARD_BRANDS,
        ]);
    }

    public function update(string $id): void
    {
        $codigo = Diagnostics::inicio('conta.atualizacao', ['user_id' => $this->userId(), 'payload' => Diagnostics::payload($_POST)]);
        try {
            $id = FinanceInput::intId($id, 'Conta', true);
            (new Account())->update($id, $this->userId(), $this->input($_POST, false, $id));
            AuditLogger::log('update', 'account', $id);
            Diagnostics::sucesso('conta.atualizacao', $codigo, ['user_id' => $this->userId(), 'account_id' => $id]);
            $this->flash('success', 'Conta atualizada.');
        } catch (Throwable $e) {
            Diagnostics::falha('conta.atualizacao', $codigo, $e, ['user_id' => $this->userId(), 'account_id' => $id]);
            $this->flash('error', Diagnostics::mensagem($e, $codigo, 'Não foi possível atualizar a conta.'));
        }
        $this->redirect('/contas');
    }

    public function toggle(string $id): void
    {
        try {
            $id = FinanceInput::intId($id, 'Conta', true);
            $account = (new Account())->findForUser($id, $this->userId());
            if (!$account) throw new \InvalidArgumentException('Conta não encontrada.');
            (new Account())->update($id, $this->userId(), [
                'name' => $account->name, 'bank_name' => $account->bank_name, 'account_type' => $account->account_type,
                'agency' => $account->agency, 'account_number' => $account->account_number,
                'bank_code' => $account->bank_code ?? null,
                'parent_id' => $account->parent_id ?? null,
                'credit_limit' => $account->credit_limit ?? null,
                'credit_available' => $account->credit_available ?? null,
                'card_last4' => $account->card_last4 ?? null,
                'card_brand' => $account->card_brand ?? null,
                'invoice_due_day' => $account->invoice_due_day ?? null,
                'investment_type_id' => $account->investment_type_id ?? null,
                'investment_rate' => $account->investment_rate ?? null,
                'investment_rate_period' => $account->investment_rate_period ?? 'annual',
                'status' => $account->status === 'active' ? 'inactive' : 'active', 'notes' => $account->notes,
            ]);
            AuditLogger::log('status', 'account', $id);
            $this->flash('success', 'Status da conta atualizado.');
        } catch (Throwable $e) { $this->flash('error', 'Não foi possível atualizar a conta.'); }
        $this->redirect('/contas');
    }

    public function destroy(string $id): void
    {
        try {
            $id = FinanceInput::intId($id, 'Conta', true);
            $model = new Account();
            $filhas = $model->countChildren($id, $this->userId());
            if ($filhas > 0) {
                throw new \InvalidArgumentException(
                    'Esta conta agrupa ' . $filhas . ' modalidade(s). Remova ou desvincule as modalidades antes de excluir a conta principal.'
                );
            }
            if (!(new Account())->delete($id, $this->userId())) throw new \RuntimeException();
            AuditLogger::log('delete', 'account', $id);
            $this->flash('success', 'Conta removida.');
        } catch (Throwable $e) {
            $this->flash('error', $e instanceof \InvalidArgumentException
                ? $e->getMessage()
                : 'A conta pode estar vinculada a lançamentos ou não existe.');
        }
        $this->redirect('/contas');
    }

    private function input(array $input, bool $withInitial, ?int $currentId = null): array
    {
        $data = [
            'name' => FinanceInput::text($input['name'] ?? null, 'Nome da conta', 120),
            'bank_name' => FinanceInput::text($input['bank_name'] ?? null, 'Banco', 120, false),
            'bank_code' => $this->bankCode($input['bank_code'] ?? null, $input['bank_name'] ?? null),
            'account_type' => FinanceInput::enum($input['account_type'] ?? 'checking', 'Tipo de conta', Account::TYPES, 'checking'),
            'agency' => FinanceInput::text($input['agency'] ?? null, 'Agência', 40, false),
            'account_number' => FinanceInput::text($input['account_number'] ?? null, 'Número da conta', 80, false),
            'status' => FinanceInput::enum($input['status'] ?? 'active', 'Status', ['active','inactive'], 'active'),
            'notes' => FinanceInput::text($input['notes'] ?? null, 'Observações', 2000, false),
            'parent_id' => $this->parentId($input['parent_id'] ?? null, $currentId),
            'investment_type_id' => null,
            'investment_rate' => null,
            'investment_rate_period' => 'annual',
        ];

        // Cartao de credito: limite, disponivel, final, bandeira e vencimento da
        // fatura. Para os demais tipos os campos ficam nulos.
        $data = array_merge($data, $this->cardFields($input, $data['account_type']));

        // Modalidade herda o banco da conta principal quando o campo vem vazio,
        // para o cartao e os relatorios nao ficarem sem instituicao.
        if ($data['parent_id'] !== null) {
            $pai = (new Account())->findForUser($data['parent_id'], $this->userId());
            if ($pai) {
                if ($data['bank_name'] === null || $data['bank_name'] === '') {
                    $data['bank_name'] = $pai->bank_name;
                }
                if (($data['bank_code'] === null || $data['bank_code'] === '') && !empty($pai->bank_code)) {
                    $data['bank_code'] = $pai->bank_code;
                }
            }
        }

        if ($data['account_type'] === 'investment') {
            $tipoId = FinanceInput::intId($input['investment_type_id'] ?? null, 'Tipo de investimento');
            if ($tipoId) {
                if (!(new InvestmentType())->findForUser($tipoId, $this->userId())) {
                    throw new \InvalidArgumentException('Tipo de investimento inválido.');
                }
                $data['investment_type_id'] = $tipoId;
            }
            $data['investment_rate'] = $this->nullableDecimal($input['investment_rate'] ?? null);
            $data['investment_rate_period'] = FinanceInput::enum($input['investment_rate_period'] ?? 'annual', 'Periodicidade', ['annual','monthly'], 'annual');
        }
        if ($withInitial) {
            $data['initial_balance'] = FinanceInput::nonNegativeAmount($input['initial_balance'] ?? 0, 'Saldo inicial');
            $data['initial_date'] = FinanceInput::date($input['initial_date'] ?? date('Y-m-d'), 'Data do saldo inicial', true);
        }
        return $data;
    }

    /**
     * Valida o vinculo de modalidade:
     * - a conta principal precisa existir e ser do mesmo usuario;
     * - o pai nao pode ser uma modalidade (apenas um nivel);
     * - uma conta que ja tem modalidades nao pode virar modalidade;
     * - ninguem pode ser modalidade de si mesma.
     */
    private function parentId(mixed $value, ?int $currentId): ?int
    {
        $id = (int) ($value ?? 0);
        if ($id <= 0) {
            return null;
        }
        if ($currentId !== null && $id === $currentId) {
            throw new \InvalidArgumentException('Uma conta não pode ser modalidade dela mesma.');
        }

        $model = new Account();
        $pai = $model->findForUser($id, $this->userId());
        if (!$pai) {
            throw new \InvalidArgumentException('Conta principal inválida.');
        }
        if (!empty($pai->parent_id)) {
            throw new \InvalidArgumentException('Escolha uma conta principal: esta já é modalidade de outra conta.');
        }
        if ($currentId !== null && $model->countChildren($currentId, $this->userId()) > 0) {
            throw new \InvalidArgumentException('Esta conta tem modalidades vinculadas e não pode virar modalidade de outra.');
        }

        return $id;
    }

    private function nullableDecimal(mixed $value): ?float
    {
        $raw = trim((string) ($value ?? ''));
        if ($raw === '') return null;
        $raw = str_replace(',', '.', $raw);
        if (!is_numeric($raw)) throw new \InvalidArgumentException('Taxa inválida.');
        return round((float) $raw, 6);
    }

    /**
     * Campos exclusivos do cartao de credito. Devolve todos nulos quando o
     * tipo da conta nao e 'credit_card', para nao guardar limite em conta
     * corrente. O disponivel, quando nao informado, comeca igual ao limite.
     *
     * @return array{credit_limit:?float,credit_available:?float,card_last4:?string,card_brand:?string,invoice_due_day:?int}
     */
    private function cardFields(array $input, string $type): array
    {
        $campos = [
            'credit_limit' => null,
            'credit_available' => null,
            'card_last4' => null,
            'card_brand' => null,
            'invoice_due_day' => null,
        ];
        if ($type !== 'credit_card') {
            return $campos;
        }

        $campos['credit_limit'] = $this->nullableAmount($input['credit_limit'] ?? null, 'Limite do cartão');
        $campos['credit_available'] = $this->nullableAmount($input['credit_available'] ?? null, 'Limite disponível');
        if ($campos['credit_available'] === null && $campos['credit_limit'] !== null) {
            $campos['credit_available'] = $campos['credit_limit'];
        }

        $digitos = preg_replace('/\D/', '', (string) ($input['card_last4'] ?? ''));
        if ($digitos !== '') {
            if (strlen($digitos) > 4) {
                $digitos = substr($digitos, -4);
            }
            if (strlen($digitos) < 4) {
                throw new \InvalidArgumentException('Informe os 4 últimos dígitos do cartão (ex.: 1234).');
            }
            $campos['card_last4'] = $digitos;
        }

        $campos['card_brand'] = FinanceInput::nullableEnum(
            $input['card_brand'] ?? null,
            'Bandeira do cartão',
            array_keys(Account::CARD_BRANDS)
        );

        $dia = preg_replace('/\D/', '', (string) ($input['invoice_due_day'] ?? ''));
        if ($dia !== '') {
            $dia = (int) $dia;
            if ($dia < 1 || $dia > 31) {
                throw new \InvalidArgumentException('O vencimento da fatura deve ser um dia entre 1 e 31.');
            }
            $campos['invoice_due_day'] = $dia;
        }

        return $campos;
    }

    /** Valor monetario opcional (vazio vira null, negativo e recusado). */
    private function nullableAmount(mixed $value, string $field): ?float
    {
        $raw = str_replace(' ', '', trim((string) ($value ?? '')));
        if ($raw === '') return null;
        if (str_contains($raw, ',')) {
            // Formato brasileiro: 1.500,00
            $raw = str_replace(['.', ','], ['', '.'], $raw);
        }
        if (!is_numeric($raw)) {
            throw new \InvalidArgumentException($field . ' inválido.');
        }
        $valor = round((float) $raw, 2);
        if ($valor < 0) {
            throw new \InvalidArgumentException($field . ' não pode ser negativo.');
        }
        return $valor;
    }

    /**
     * Codigo COMPE da instituicao. Aceita apenas 3 digitos; quando o campo
     * vem vazio (texto livre), tenta descobrir pelo nome digitado.
     */
    private function bankCode(mixed $codigo, mixed $nome): ?string
    {
        $digitos = preg_replace('/\D/', '', (string) $codigo);
        if ($digitos !== '' && strlen($digitos) <= 3) {
            return str_pad($digitos, 3, '0', STR_PAD_LEFT);
        }

        $nome = trim((string) $nome);
        if ($nome === '') {
            return null;
        }

        try {
            $achado = (new \App\Models\Bank())->search($nome, 1);
            return $achado !== [] ? (string) ($achado[0]->compe ?? '') ?: null : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    private function flash(string $type, string $message): void { $_SESSION['flash'] = ['type' => $type, 'message' => $message]; }
}
