/**
 * Fatura do cartão — seleção de compras, valor e rateio entre contas.
 *
 * Regras:
 *  - "Pagar a fatura toda" usa todas as compras em aberto;
 *  - "Somente as marcadas" usa os checkboxes;
 *  - "Outro valor" paga um valor livre, abatendo as compras mais antigas;
 *  - o rateio (uma linha por conta) precisa fechar com o valor do pagamento.
 */
(function () {
    'use strict';

    var form = document.querySelector('[data-invoice-form]');
    if (!form) {
        return;
    }

    var itens = Array.prototype.slice.call(form.querySelectorAll('[data-invoice-item]'));
    var selecionadoEl = form.querySelector('[data-invoice-selected]');
    var alocadoEl = form.querySelector('[data-invoice-allocated]');
    var faltaEl = form.querySelector('[data-invoice-left]');
    var amountBox = form.querySelector('[data-invoice-amount]');
    var amountInput = form.querySelector('[data-invoice-amount-input]');
    var sourcesBox = form.querySelector('[data-invoice-sources]');
    var addBtn = form.querySelector('[data-invoice-add]');
    var submitBtn = form.querySelector('[data-invoice-submit]');

    function money(valor) {
        return 'R$ ' + (Math.round(valor * 100) / 100).toLocaleString('pt-BR', {
            minimumFractionDigits: 2, maximumFractionDigits: 2
        });
    }

    function paraNumero(texto) {
        if (!texto) {
            return 0;
        }
        var limpo = String(texto).replace(/[R$\s.]/g, '').replace(',', '.');
        var numero = parseFloat(limpo);
        return isNaN(numero) ? 0 : numero;
    }

    // data-open vem do PHP no formato 1234.56 (ponto decimal), então não pode
    // passar pela limpeza de milhar usada nos campos digitados.
    function valorAberto(item) {
        var numero = parseFloat(item.getAttribute('data-open'));
        return isNaN(numero) ? 0 : numero;
    }

    function modo() {
        var marcado = form.querySelector('[data-invoice-mode]:checked');
        return marcado ? marcado.value : 'total';
    }

    function totalSelecionado() {
        if (modo() === 'total') {
            return itens.reduce(function (soma, item) {
                return soma + valorAberto(item);
            }, 0);
        }
        return itens.reduce(function (soma, item) {
            return item.checked ? soma + valorAberto(item) : soma;
        }, 0);
    }

    function valorAlvo() {
        if (modo() === 'amount') {
            return paraNumero(amountInput.value);
        }
        return totalSelecionado();
    }

    function linhas() {
        return Array.prototype.slice.call(sourcesBox.querySelectorAll('[data-invoice-source]'));
    }

    function totalAlocado() {
        return linhas().reduce(function (soma, linha) {
            return soma + paraNumero(linha.querySelector('[data-invoice-value]').value);
        }, 0);
    }

    function atualizar() {
        var alvo = valorAlvo();
        var alocado = totalAlocado();
        if (selecionadoEl) {
            selecionadoEl.textContent = money(totalSelecionado());
        }
        if (alocadoEl) {
            alocadoEl.textContent = money(alocado);
        }
        if (faltaEl) {
            var falta = alvo - alocado;
            faltaEl.textContent = money(Math.abs(falta));
            faltaEl.parentElement.classList.toggle('is-ok', Math.abs(falta) < 0.011);
            faltaEl.parentElement.classList.toggle('is-short', falta > 0.011);
        }
        if (submitBtn) {
            submitBtn.disabled = alvo <= 0 || Math.abs(alvo - alocado) > 0.011;
        }
    }

    function distribuir() {
        // Com uma única conta, ela recebe o valor do pagamento.
        var lista = linhas();
        if (lista.length === 1) {
            lista[0].querySelector('[data-invoice-value]').value = valorAlvo().toFixed(2).replace('.', ',');
        }
        atualizar();
    }

    form.querySelectorAll('[data-invoice-mode]').forEach(function (radio) {
        radio.addEventListener('change', function () {
            var parcial = modo() === 'amount';
            if (amountBox) {
                amountBox.hidden = !parcial;
            }
            if (parcial && amountInput && !amountInput.value) {
                amountInput.value = totalSelecionado().toFixed(2).replace('.', ',');
            }
            distribuir();
        });
    });

    itens.forEach(function (item) {
        item.addEventListener('change', function () {
            var todas = form.querySelector('[data-invoice-all]');
            if (todas) {
                todas.checked = itens.every(function (i) { return i.checked; });
            }
            distribuir();
        });
    });

    var todasBox = form.querySelector('[data-invoice-all]');
    if (todasBox) {
        todasBox.addEventListener('change', function () {
            itens.forEach(function (item) { item.checked = todasBox.checked; });
            distribuir();
        });
    }

    if (amountInput) {
        amountInput.addEventListener('input', distribuir);
    }

    if (addBtn) {
        addBtn.addEventListener('click', function () {
            var modelo = linhas()[0];
            if (!modelo) {
                return;
            }
            var nova = modelo.cloneNode(true);
            nova.querySelector('[data-invoice-value]').value = '';
            sourcesBox.appendChild(nova);
            atualizar();
        });
    }

    sourcesBox.addEventListener('input', function (evento) {
        if (evento.target.matches('[data-invoice-value]')) {
            atualizar();
        }
    });

    sourcesBox.addEventListener('click', function (evento) {
        var remover = evento.target.closest('[data-invoice-remove]');
        if (!remover || linhas().length <= 1) {
            return;
        }
        remover.closest('[data-invoice-source]').remove();
        atualizar();
    });

    form.addEventListener('submit', function (evento) {
        var alvo = valorAlvo();
        var alocado = totalAlocado();
        if (alvo <= 0) {
            evento.preventDefault();
            window.alert('Selecione ao menos uma compra ou informe um valor.');
            return;
        }
        if (Math.abs(alvo - alocado) > 0.011) {
            evento.preventDefault();
            window.alert('O rateio entre as contas (' + money(alocado) + ') precisa fechar com o valor do pagamento (' + money(alvo) + ').');
            return;
        }
        // Converte as linhas visíveis em allocations[<account_id>] = valor
        form.querySelectorAll('input[data-invoice-hidden]').forEach(function (antigo) {
            antigo.remove();
        });
        linhas().forEach(function (linha) {
            var conta = linha.querySelector('[data-invoice-account]');
            var valor = linha.querySelector('[data-invoice-value]');
            if (!conta || !valor || paraNumero(valor.value) <= 0) {
                return;
            }
            var oculto = document.createElement('input');
            oculto.type = 'hidden';
            oculto.setAttribute('data-invoice-hidden', '1');
            oculto.name = 'allocations[' + conta.value + ']';
            oculto.value = valor.value;
            form.appendChild(oculto);
        });
    });

    distribuir();
})();
