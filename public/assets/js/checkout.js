/*
 * Total do checkout na tela: muda o endereço ou a forma de entrega e o resumo
 * se atualiza sem recarregar. A base e o total de cada modalidade vêm prontos
 * do servidor, em centavos (`data-checkout-base` na seção e `data-total` em
 * cada opção de entrega).
 *
 * É só apresentação: o script troca o número na tela e não faz conta de
 * dinheiro. Quem fecha o pedido é o servidor, que recalcula tudo e ignora
 * qualquer valor vindo do navegador.
 */
(function () {
	var section = document.querySelector('.checkout[data-checkout-subtotal]');

	if (section === null) {
		return;
	}

	// Já vem `max(0, subtotal - desconto)` calculado no servidor.
	var base = Number(section.dataset.checkoutBase || 0);
	var freteValor = document.getElementById('checkout-shipping-value');
	var totalValor = document.getElementById('checkout-total-value');

	if (freteValor === null || totalValor === null) {
		return;
	}

	var formatar = function (centavos) {
		var reais = (centavos / 100).toFixed(2).replace('.', ',');
		return 'R$ ' + reais.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
	};

	var entregas = Array.prototype.slice.call(document.querySelectorAll('.checkout-shipping__radio'));
	var enderecos = Array.prototype.slice.call(document.querySelectorAll('.checkout-address__radio'));

	var pintar = function () {
		var escolhida = entregas.filter(function (radio) { return radio.checked; })[0];

		if (!escolhida) {
			freteValor.textContent = 'Escolha a entrega';
			totalValor.textContent = formatar(base);
			return;
		}

		freteValor.textContent = escolhida.dataset.priceLabel;
		totalValor.textContent = formatar(Number(escolhida.dataset.total || 0));

		var bloco = escolhida.closest('.checkout-shipping');
		var nota = document.getElementById('checkout-shipping-note');

		if (nota !== null) {
			var texto = bloco !== null ? bloco.querySelector('.checkout-shipping__note') : null;
			nota.textContent = texto !== null ? texto.textContent : '';
			nota.parentElement.hidden = nota.textContent === '';
		}
	};

	enderecos.forEach(function (endereco) {
		endereco.addEventListener('change', function () {
			entregas.forEach(function (radio) { radio.checked = false; });

			var primeira = document.querySelector(
				'.checkout-shipping[data-address="' + endereco.value + '"] .checkout-shipping__radio'
			);

			if (primeira !== null) {
				primeira.checked = true;
			}

			document.querySelectorAll('.checkout-address').forEach(function (cartao) {
				cartao.classList.toggle(
					'checkout-address--escolhido',
					cartao.querySelector('.checkout-address__radio') === endereco
				);
			});

			pintar();
		});
	});

	entregas.forEach(function (entrega) {
		entrega.addEventListener('change', function () {
			var endereco = document.querySelector(
				'.checkout-address__radio[value="' + entrega.dataset.address + '"]'
			);

			if (endereco !== null) {
				endereco.checked = true;
			}

			pintar();
		});
	});

	pintar();
})();
