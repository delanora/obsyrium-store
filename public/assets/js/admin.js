/*
 * Painel: as categorias do produto ficam num menu de marcas (como o de cor),
 * com as escolhidas em etiquetas lado a lado e a subcategoria de cada uma
 * logo abaixo. No cadastro de categoria, a marca "Subcategoria" abre o
 * "Subcategoria de".
 *
 * Sem este script o menu abre pelo próprio <details> e as marcas continuam
 * funcionando; só as etiquetas e o resumo ficam sem atualizar. O servidor
 * ignora subcategoria de categoria não marcada.
 */
(function () {
    'use strict';

    var cada = function (lista, acao) {
        Array.prototype.forEach.call(lista, acao);
    };

    // Produto: menu de categorias com mais de uma escolha. As marcadas viram
    // etiquetas lado a lado, a subcategoria de cada uma aparece abaixo e o
    // "×" da etiqueta desmarca.
    cada(document.querySelectorAll('[data-categories-field]'), function (campo) {
        var menu = campo.querySelector('[data-categories-menu]');
        var resumo = campo.querySelector('[data-categories-summary]');
        var etiquetas = campo.querySelector('[data-categories-chips]');
        var caixas = campo.querySelectorAll('[data-category-toggle]');

        if (!menu || !etiquetas) {
            return;
        }

        var atualizar = function () {
            etiquetas.innerHTML = '';

            var marcadas = 0;

            cada(caixas, function (caixa) {
                var sub = campo.querySelector('[data-category-sub-for="' + caixa.value + '"]');

                if (sub) {
                    sub.hidden = !caixa.checked;

                    if (!caixa.checked) {
                        var seletor = sub.querySelector('select');

                        if (seletor) {
                            seletor.value = '';
                        }
                    }
                }

                if (!caixa.checked) {
                    return;
                }

                marcadas += 1;

                var nome = caixa.getAttribute('data-category-name');
                var etiqueta = document.createElement('li');
                var texto = document.createElement('span');
                var remover = document.createElement('button');

                etiqueta.className = 'field__chip';
                texto.textContent = nome;
                remover.type = 'button';
                remover.className = 'field__chip__remove';
                remover.setAttribute('data-category-remove', caixa.value);
                remover.setAttribute('aria-label', 'Remover a categoria ' + nome);
                remover.textContent = '×';

                etiqueta.appendChild(texto);
                etiqueta.appendChild(remover);
                etiquetas.appendChild(etiqueta);
            });

            if (resumo) {
                resumo.textContent = marcadas === 0
                    ? 'Escolha as categorias'
                    : (marcadas === 1 ? '1 categoria escolhida' : marcadas + ' categorias escolhidas');
            }
        };

        cada(caixas, function (caixa) {
            caixa.addEventListener('change', atualizar);
        });

        etiquetas.addEventListener('click', function (evento) {
            var botao = evento.target.closest('[data-category-remove]');

            if (!botao) {
                return;
            }

            var caixa = campo.querySelector('[data-category-toggle][value="' + botao.getAttribute('data-category-remove') + '"]');

            if (caixa) {
                caixa.checked = false;
                caixa.dispatchEvent(new Event('change', { bubbles: true }));
            }
        });

        // O × de cada linha apaga a categoria: o formulário vai para a rota de
        // exclusão. Sem JavaScript ele já envia; aqui só pede confirmação.
        cada(campo.querySelectorAll('[data-category-delete]'), function (apagar) {
            apagar.addEventListener('click', function (evento) {
                var aviso = 'Apagar a categoria "' + apagar.getAttribute('data-category-name') + '"? Ela sai da lista.';

                if (!window.confirm(aviso)) {
                    evento.preventDefault();
                }
            });
        });

        document.addEventListener('click', function (evento) {
            if (menu.open && !campo.contains(evento.target)) {
                menu.open = false;
            }
        });

        campo.addEventListener('keydown', function (evento) {
            if (evento.key === 'Escape' && menu.open) {
                menu.open = false;
                menu.querySelector('summary').focus();
            }
        });

        atualizar();
    });

    // Categoria: a marca de subcategoria abre o "Subcategoria de".
    cada(document.querySelectorAll('[data-subcategory-toggle]'), function (marca) {
        var campo = document.querySelector('[data-subcategory-field]');

        if (!campo) {
            return;
        }

        var atualizar = function () {
            campo.hidden = !marca.checked;
        };

        marca.addEventListener('change', atualizar);
        atualizar();
    });

    // Novo modelo: a tela é a própria página do item. O que é derivado — o
    // valor no pix e o selo de desconto — é calculado enquanto se digita o
    // preço; o resto são campos de verdade no lugar onde o texto aparece.
    cada(document.querySelectorAll('[data-pdp]'), function (form) {
        var preco = form.querySelector('#price');
        var cheio = form.querySelector('#compare_price');
        var pix = form.querySelector('[data-pdp-pix]');
        var selo = form.querySelector('[data-pdp-off]');
        // O desconto vem da tela, que o lê de Price::PIX_DISCOUNT_PERCENT.
        var descontoPix = pix ? Number(pix.getAttribute('data-pix-discount')) || 0 : 0;

        if (!preco) {
            return;
        }

        var dinheiro = new Intl.NumberFormat('pt-BR', {
            style: 'currency',
            currency: 'BRL'
        });

        var numero = function (texto) {
            var limpo = String(texto || '').replace(/[^\d.,]/g, '');

            if (limpo === '') {
                return 0;
            }

            if (limpo.indexOf(',') >= 0) {
                limpo = limpo.replace(/\./g, '').replace(',', '.');
            }

            var valor = parseFloat(limpo);

            return isNaN(valor) ? 0 : valor;
        };

        var atualizar = function () {
            var valor = numero(preco.value);
            var de = numero(cheio ? cheio.value : '');
            var desconto = de > valor && valor > 0 ? Math.round((1 - valor / de) * 100) : 0;

            if (pix) {
                pix.textContent = dinheiro.format(valor * (1 - descontoPix / 100));
            }

            if (selo) {
                selo.hidden = desconto === 0;
                selo.textContent = '-' + desconto + '%';
            }
        };

        preco.addEventListener('input', atualizar);

        if (cheio) {
            cheio.addEventListener('input', atualizar);
        }

        atualizar();
    });

    // Fotos: moldura de arrastar e clicar, com prévia do que foi escolhido. O
    // arquivo continua entrando no mesmo <input type="file">, então o envio é o
    // do formulário — sem um segundo caminho no servidor. O botão só habilita
    // quando há arquivo; sem JavaScript ele nasce ativo e o `required` do campo
    // cuida do envio vazio.
    cada(document.querySelectorAll('[data-upload]'), function (area) {
        var campo = area.querySelector('input[type="file"]');
        var previa = area.querySelector('[data-upload-preview]');
        var contagem = area.querySelector('[data-upload-count]');
        var enviar = area.querySelector('[data-upload-submit]');
        var suportaTroca = typeof DataTransfer === 'function';
        var enderecos = [];

        if (!campo) {
            return;
        }

        if (!campo.multiple) {
            area.classList.add('admin-drop--single');
        }

        if (enviar) {
            enviar.disabled = true;
        }

        var desenhar = function () {
            var arquivos = Array.prototype.slice.call(campo.files || []);

            cada(enderecos, function (url) {
                URL.revokeObjectURL(url);
            });

            enderecos = [];

            if (previa) {
                previa.innerHTML = '';
                previa.hidden = arquivos.length === 0;
            }

            arquivos.forEach(function (arquivo, indice) {
                if (!previa) {
                    return;
                }

                var url = URL.createObjectURL(arquivo);
                var item = document.createElement('li');
                item.className = 'admin-drop__file';
                enderecos.push(url);

                var imagem = document.createElement('img');
                imagem.src = url;
                imagem.alt = '';
                item.appendChild(imagem);

                var nome = document.createElement('span');
                nome.className = 'admin-drop__file-name';
                nome.textContent = arquivo.name;
                item.appendChild(nome);

                if (suportaTroca) {
                    var tirar = document.createElement('button');
                    tirar.type = 'button';
                    tirar.className = 'admin-drop__remove';
                    tirar.setAttribute('aria-label', 'Remover ' + arquivo.name);
                    tirar.textContent = '×';

                    tirar.addEventListener('click', function (evento) {
                        evento.preventDefault();
                        evento.stopPropagation();

                        var sacola = new DataTransfer();

                        Array.prototype.forEach.call(campo.files, function (outro, posicao) {
                            if (posicao !== indice) {
                                sacola.items.add(outro);
                            }
                        });

                        campo.files = sacola.files;
                        desenhar();
                    });

                    item.appendChild(tirar);
                }

                previa.appendChild(item);
            });

            if (contagem) {
                contagem.hidden = arquivos.length === 0;
                contagem.textContent = arquivos.length === 1
                    ? '1 foto escolhida'
                    : arquivos.length + ' fotos escolhidas';
            }

            area.classList.toggle('is-filled', arquivos.length > 0);

            if (enviar) {
                enviar.disabled = arquivos.length === 0;
            }
        };

        campo.addEventListener('change', desenhar);

        if (!suportaTroca) {
            return;
        }

        var marcar = function (ligado) {
            area.classList.toggle('is-dragover', ligado);
        };

        area.addEventListener('dragover', function (evento) {
            evento.preventDefault();
            marcar(true);
        });

        area.addEventListener('dragleave', function (evento) {
            if (!area.contains(evento.relatedTarget)) {
                marcar(false);
            }
        });

        // Soltar de novo soma às fotos já escolhidas: quem arrasta duas vezes
        // espera as duas na lista, não a última apenas.
        area.addEventListener('drop', function (evento) {
            evento.preventDefault();
            marcar(false);

            var aceitos = Array.prototype.filter.call(evento.dataTransfer.files, function (arquivo) {
                return arquivo.type.indexOf('image/') === 0;
            });

            if (aceitos.length === 0) {
                return;
            }

            if (!campo.multiple) {
                aceitos = aceitos.slice(0, 1);
            }

            var sacola = new DataTransfer();

            if (campo.multiple) {
                cada(campo.files, function (arquivo) {
                    sacola.items.add(arquivo);
                });
            }

            cada(aceitos, function (arquivo) {
                sacola.items.add(arquivo);
            });

            campo.files = sacola.files;
            campo.dispatchEvent(new Event('change', { bubbles: true }));
        });

        desenhar();
    });

    // Cor: o próprio campo é o drop down — ao focar, mostra a lista das cores
    // dentro dele. Cada linha preenche o campo e o × da linha apaga aquela cor.
    // Digitar um nome que não está na lista já vale como cor nova: nada de
    // campo separado. Sem este script o campo continua sendo um texto comum.
    cada(document.querySelectorAll('[data-color-field]'), function (campo) {
        var entrada = campo.querySelector('[data-color-input]');
        var painel = campo.querySelector('[data-color-panel]');
        var botao = campo.querySelector('[data-color-toggle]');
        var vazio = campo.querySelector('[data-color-empty]');

        if (!entrada || !painel) {
            return;
        }

        var opcoes = painel.querySelectorAll('[data-color-pick]');

        var abrir = function (aberto) {
            painel.hidden = !aberto;
            entrada.setAttribute('aria-expanded', aberto ? 'true' : 'false');
        };

        var filtrar = function () {
            var termo = entrada.value.trim().toLowerCase();
            var achou = 0;

            cada(opcoes, function (opcao) {
                var nome = opcao.getAttribute('data-color-pick').toLowerCase();
                var mostra = termo === '' || nome.indexOf(termo) !== -1;

                opcao.parentNode.hidden = !mostra;
                achou += mostra ? 1 : 0;
            });

            if (vazio) {
                vazio.hidden = achou > 0;
            }
        };

        entrada.addEventListener('focus', function () {
            filtrar();
            abrir(true);
        });

        entrada.addEventListener('input', function () {
            filtrar();
            abrir(true);
        });

        if (botao) {
            botao.addEventListener('click', function () {
                filtrar();
                abrir(painel.hidden);

                if (!painel.hidden) {
                    entrada.focus();
                }
            });
        }

        cada(opcoes, function (opcao) {
            opcao.addEventListener('click', function () {
                entrada.value = opcao.getAttribute('data-color-pick');

                // Focar abre a lista; fechar vem depois para ela não reabrir.
                entrada.focus();
                abrir(false);
            });
        });

        // O × apaga a cor da linha. Sem JavaScript ele já envia o formulário;
        // aqui só pede confirmação.
        cada(campo.querySelectorAll('[data-color-remove]'), function (remover) {
            remover.addEventListener('click', function (evento) {
                var aviso = 'Apagar a cor "' + remover.value + '"? Ela sai da lista do seletor.';

                if (!window.confirm(aviso)) {
                    evento.preventDefault();
                }
            });
        });

        		campo.addEventListener('keydown', function (evento) {
			if (evento.key === 'Enter' && evento.target === entrada && !painel.hidden) {
				evento.preventDefault();
			}

			if (evento.key === 'Escape') {
				entrada.focus();
				abrir(false);
			}
		});

		document.addEventListener('click', function (evento) {
			if (!campo.contains(evento.target)) {
				abrir(false);
			}
		});
	});

	// Topo da loja: cada foto é um card e abre uma janela com a prévia do topo
	// no alto. A prévia acompanha os campos enquanto o administrador digita, e
	// fechar sem salvar devolve os campos ao que está gravado.
	cada(document.querySelectorAll('[data-hero-dialog]'), function (janela) {
		var id = janela.getAttribute('data-hero-dialog');
		var card = document.querySelector('[data-hero-open="' + id + '"]');

		if (!card || typeof janela.showModal !== 'function') {
			return;
		}

		var campo = function (nome) {
			return janela.querySelector('[name="' + nome + '"]');
		};

		var valor = function (nome) {
			var entrada = campo(nome);

			return entrada ? entrada.value.trim() : '';
		};

		var previa = {
			miolo: janela.querySelector('[data-preview-inner]'),
			veu: janela.querySelector('[data-preview-shade]'),
			selo: janela.querySelector('[data-preview-hidden]'),
			sobrancelha: janela.querySelector('[data-preview-eyebrow]'),
			titulo: janela.querySelector('[data-preview-title]'),
			texto: janela.querySelector('[data-preview-text]'),
			botao: janela.querySelector('[data-preview-button]')
		};

		var sincronizar = function () {
			if (!previa.miolo) {
				return;
			}

			var sobrancelha = valor('eyebrow');
			var titulo = valor('title');
			var texto = valor('text');
			var rotulo = valor('button_label');
			var link = valor('button_href');
			var escondida = campo('is_active') ? !campo('is_active').checked : false;
			var temTexto = sobrancelha !== '' || titulo !== '' || texto !== '' || rotulo !== '';

			previa.veu.hidden = !temTexto;
			previa.miolo.hidden = !temTexto;
			previa.sobrancelha.textContent = sobrancelha;
			previa.sobrancelha.hidden = sobrancelha === '';
			previa.titulo.textContent = titulo;
			previa.titulo.hidden = titulo === '';
			previa.texto.textContent = texto;
			previa.texto.hidden = texto === '';
			previa.botao.textContent = rotulo;
			previa.botao.hidden = rotulo === '' || link === '';
			previa.selo.hidden = !escondida;
		};

		card.addEventListener('click', function () {
			var formulario = janela.querySelector('[data-hero-form]');

			// Reabrir sempre parte do que está gravado: o que foi digitado e não
			// enviado não fica pela metade na prévia.
			if (formulario) {
				formulario.reset();
			}

			sincronizar();
			janela.showModal();

			var primeiro = campo('eyebrow');

			if (primeiro) {
				primeiro.focus();
			}
		});

		cada(janela.querySelectorAll('[data-hero-close]'), function (botao) {
			botao.addEventListener('click', function () {
				janela.close();
			});
		});

		janela.addEventListener('input', sincronizar);
		janela.addEventListener('change', sincronizar);

		// Clique no fundo escuro fecha; Esc já é do próprio <dialog>.
		janela.addEventListener('click', function (evento) {
			if (evento.target === janela) {
				janela.close();
			}
		});

		// Fechar sem salvar também devolve os campos ao que está gravado, nos
		// navegadores que disparam o evento. Abrir já reseta de qualquer forma.
		janela.addEventListener('close', function () {
			var formulario = janela.querySelector('[data-hero-form]');

			if (formulario) {
				formulario.reset();
			}

			sincronizar();
		});
	});

	// Trocar a foto do slide: o lápis no canto da prévia abre o seletor de
	// arquivo e o formulário é enviado assim que a foto é escolhida, para a
	// imagem nova entrar sem passo extra.
	cada(document.querySelectorAll('[data-hero-photo-open]'), function (botao) {
		var campo = document.getElementById(botao.getAttribute('data-hero-photo-open'));

		if (!campo) {
			return;
		}

		botao.addEventListener('click', function () {
			campo.click();
		});

		campo.addEventListener('change', function () {
			if (campo.files && campo.files.length > 0 && campo.form) {
				campo.form.submit();
			}
		});
	});

	// Ações destrutivas que pedem confirmação. Sem JavaScript o formulário já
	// envia; aqui só evita a lixeira e a exclusão por engano.
	cada(document.querySelectorAll('form[data-confirm]'), function (formulario) {
		formulario.addEventListener('submit', function (evento) {
			if (!window.confirm(formulario.getAttribute('data-confirm'))) {
				evento.preventDefault();
			}
		});
	});
})();
