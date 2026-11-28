/*
 * Aviso de retorno do site e do painel.
 *
 * O sucesso fecha sozinho depois de sete segundos; o erro espera o clique no
 * botão. Passar o mouse ou focar o aviso pausa a contagem (e a barra de
 * progresso, pelo CSS), para dar tempo de ler. Funciona em qualquer página que
 * inclua `partials/flash.php`, sem depender do restante do site.js.
 */

(function () {
    'use strict';

    var avisosDeRetorno = document.querySelectorAll('[data-flash]');

    for (var indiceAviso = 0; indiceAviso < avisosDeRetorno.length; indiceAviso++) {
        (function (aviso) {
            var saindo = false;

            var fechar = function () {
                if (saindo) {
                    return;
                }

                saindo = true;
                aviso.classList.add('flash--saindo');

                window.setTimeout(function () {
                    aviso.remove();
                }, 200);
            };

            var botao = aviso.querySelector('[data-flash-close]');

            if (botao) {
                botao.addEventListener('click', fechar);
            }

            if (!aviso.hasAttribute('data-flash-autoclose')) {
                return;
            }

            var restante = 7000;
            var inicio = 0;
            var relogio = 0;

            var agendar = function () {
                inicio = Date.now();
                relogio = window.setTimeout(fechar, restante);
            };

            var pausar = function () {
                window.clearTimeout(relogio);
                restante = Math.max(0, restante - (Date.now() - inicio));
            };

            var retomar = function () {
                if (restante > 0 && !saindo) {
                    agendar();
                }
            };

            agendar();

            aviso.addEventListener('mouseenter', pausar);
            aviso.addEventListener('mouseleave', retomar);
            aviso.addEventListener('focusin', pausar);
            aviso.addEventListener('focusout', retomar);
        })(avisosDeRetorno[indiceAviso]);
    }
})();
