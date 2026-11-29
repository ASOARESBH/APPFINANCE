# Regras para quem altera o SOMASE (pessoa ou agente)

Estas regras valem para qualquer alteração neste repositório. Elas existem para que o
sistema continue previsível e documentado.

## 1. Manual sempre atualizado (obrigatório)

O manual do usuário é o arquivo **`docs/MANUAL.md`**, exibido em `/manual` (menu
**Manual**, abaixo de Suporte técnico).

Toda funcionalidade **nova** ou **alterada** precisa, na mesma entrega:

1. atualizar a seção do módulo afetado em `docs/MANUAL.md` (texto da tela, caminhos,
   regras de negócio e o que o usuário vê);
2. acrescentar uma linha no **Histórico de versões** do manual com a migration da
   rodada (ex.: `- **0012** — ...`);
3. rodar `php tests/FeaturesTest.php`. Ele falha se a versão atual do schema não
   aparecer no histórico do manual ou se as seções obrigatórias sumirem.

Não edite o HTML de `/manual`: a página é gerada a partir do markdown.

## 2. Banco de dados

- Toda mudança de estrutura vira uma migration idempotente em `database/migrations/`.
- Registre a migration em `app/Core/Schema.php` (`MIGRATIONS` e, se criar tabela,
  `TABLE_MIGRATION`) e em `public/_atualizar.php` (`MIGRACOES`).
- Gere o PostgreSQL (`python3 tools/build_postgres_sql.py --validar`) e os pacotes
  (`python3 tools/build_sql.py`).
- Nunca use `somase_instalacao_completa.sql` para atualizar banco com dados.

## 3. Verificação antes de entregar

```bash
php -l <arquivo alterado>
node --check public/assets/js/*.js
php tests/FeaturesTest.php
php tests/CardInvoiceTest.php      # quando mexer em cartão/fatura
php tests/SmokeTest.php            # precisa de banco
bash tools/validar_tudo.sh
```

## 4. Entrega

- Commit na branch `main` com mensagem em português explicando o que mudou.
- Pacotes em `/home/ubuntu/entrega/`: correção (arquivos alterados), deploy completo,
  SQL da rodada e relatório em PDF.
- Ordem de aplicação em produção: banco (migration ou `_atualizar.php`) e depois os
  arquivos.
