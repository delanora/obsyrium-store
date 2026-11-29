/*
 * Marca cedo que o JavaScript está ligado: os estados iniciais das animações
 * dependem de `html.js`. Se o restante do script não carregar, o evento `load`
 * remove a classe e o conteúdo aparece estático, sem nada escondido.
 *
 * Fica num arquivo — e não embutido no layout — para a política de conteúdo
 * poder proibir script inline.
 */
document.documentElement.classList.add('js');

window.addEventListener('load', function () {
	if (!window.__obsyriumReady) {
		document.documentElement.classList.remove('js');
	}
});
