# Roadmap — Obsyrium Store

**Objetivo:** concluir o desenvolvimento da loja e liberar a aplicação para o lançamento comercial.

**Referência:** branch `main`, commit `e78a3f9` — 05/12/2026.

## 1. Estado atual

| Módulo | Status |
| --- | --- |
| Arquitetura, banco de dados e migrations | Implementado |
| Vitrine, catálogo e páginas institucionais | Implementado |
| Produtos, categorias, cores, tamanhos e guia de medidas | Implementado |
| Cadastro, autenticação, Google OAuth e recuperação de senha | Implementado |
| Área do cliente e endereços | Implementado |
| Carrinho e checkout | Implementado |
| Pedidos, histórico e movimentação de estoque | Implementado |
| Painel administrativo, equipe e auditoria | Implementado |
| Cupons e avaliações | Implementado |
| Cotação de frete e rastreamento | Implementado |
| E-mails transacionais | Implementado |
| SEO e sitemap | Implementado |
| Exportação e anonimização de dados pessoais | Implementado |
| Segurança, privacidade e retenção de dados | Parcial |
| Backup e recuperação integral | Parcial |
| Acessibilidade | Parcial |
| Integração de pagamentos | Pendente |
| Expiração automática de pedidos não pagos | Pendente |
| Integração contínua (CI) | Implementado |
| Homologação comercial e liberação para lançamento | Pendente |

## 2. Caminho para conclusão

### Etapa 01 — Fundação para finalizar o checkout

- [x] Configurar CI no GitHub com lint PHP, auditoria de dependências e execução da suíte PHPUnit em banco isolado. *(workflow aprovado no GitHub Actions em 05/12/2026, execução `47572478166`)*
- [x] Remover chamadas externas de frete de dentro das transações críticas de pedidos. *(cotação movida para antes do `BEGIN`, com aviso de revisão quando o frete é recotado com transação aberta, 05/12/2026)*
- [x] Validar a validade da cotação e sua correspondência com endereço, itens e valores do carrinho. *(retrato guardado na sessão e conferido com dados locais no fechamento, 05/12/2026)*
- [x] Garantir a consistência do total do pedido entre vitrine, carrinho, checkout e persistência. *(cálculos centralizados em `App\Support\Price`; retrato com cupom, desconto e total por modalidade; id opaco por renderização; 06/12/2026)*
- [x] Executar os testes de regressão e concorrência do checkout. *(429 testes e 4.874 asserções, incluindo corrida pela última unidade e pelo último uso de cupom; 06/12/2026)*

### Etapa 02 — Estrutura financeira e reserva de estoque

- [x] Definir o provedor de pagamento e as modalidades comerciais aceitas. *(Mercado Pago, BRL e Pix em 30 minutos fixos; Pix, desconto e parcelamento configuráveis em `/admin/pagamentos`, com padrões centralizados; 06/12/2026)*
- [x] Consolidar o modelo de cobranças, tentativas, transações e reembolsos. *(migrations incrementais `000041`–`000045`, retrato comercial imutável, idempotência, reembolsos e inconsistências; 07/12/2026)*
- [x] Definir as transições válidas entre estados de pagamento e pedido. *(matriz de cobrança, tentativa e reembolso em `PaymentState`, compatibilidade documentada com os estados de `OrderService`; 07/12/2026)*
- [ ] Definir os prazos de pagamento e a política de reserva de estoque.
- [ ] Adequar a baixa atual de estoque ao ciclo de reserva, confirmação e liberação, sem duplicar movimentações.
- [ ] Adequar o consumo e a devolução de cupons ao ciclo de pagamento e cancelamento.
- [ ] Implementar idempotência e testes de concorrência para as operações financeiras e de estoque.

### Etapa 03 — Integração do gateway de pagamento

- [ ] Configurar credenciais e ambiente de homologação do provedor.
- [ ] Implementar serviço de integração com o gateway.
- [ ] Implementar geração de cobranças por Pix.
- [ ] Implementar pagamento por cartão de crédito com tokenização ou checkout hospedado pelo provedor.
- [ ] Implementar parcelamento, descontos por modalidade e exibição dos valores efetivos.
- [ ] Integrar a seleção e a execução do pagamento ao checkout.
- [ ] Implementar exibição do estado da cobrança e retomada de pagamentos pendentes.
- [ ] Implementar tratamento de pagamentos recusados, falhas de comunicação e novas tentativas sem cobranças duplicadas.
- [ ] Implementar testes da integração de pagamento em ambiente simulado e sandbox.

### Etapa 04 — Confirmação, expiração e conciliação de pagamentos

- [ ] Implementar recepção e autenticação de webhooks do provedor.
- [ ] Implementar processamento persistente e idempotente dos eventos financeiros.
- [ ] Validar identificador, valor, moeda e situação da cobrança antes de confirmar o pagamento.
- [ ] Atualizar automaticamente o pedido e confirmar a reserva de estoque após aprovação.
- [ ] Implementar expiração automática de cobranças e pedidos não pagos.
- [ ] Liberar estoque e ajustar o uso de cupons em cancelamentos e expirações.
- [ ] Tratar eventos duplicados, atrasados, fora de ordem e pagamentos recebidos após expiração.
- [ ] Implementar conciliação periódica entre o gateway e os registros locais.
- [ ] Integrar informações financeiras e divergências ao painel administrativo.
- [ ] Restringir alterações manuais de situação financeira e registrar exceções em auditoria.
- [ ] Validar o ciclo completo de pagamentos, pedidos e estoque.

### Etapa 05 — Cancelamentos, devoluções e pós-venda

- [ ] Definir os fluxos de cancelamento, devolução, troca e reembolso.
- [ ] Integrar estornos e reembolsos ao provedor de pagamento.
- [ ] Registrar reembolsos totais e parciais, quando aplicáveis.
- [ ] Implementar tratamento de contestações de pagamento conforme o provedor.
- [ ] Integrar os estados de pós-venda à área do cliente e ao painel administrativo.
- [ ] Garantir a consistência entre reembolso, situação do pedido, estoque e cupom.
- [ ] Validar os e-mails e o histórico dos eventos de pós-venda.

### Etapa 06 — Logística e operação comercial

- [ ] Homologar a integração com Melhor Envio e o fallback de frete.
- [ ] Validar pesos, dimensões, embalagens, prazos e regras de frete.
- [ ] Validar separação, etiquetas, postagem, rastreamento e confirmação de entrega.
- [ ] Definir e implementar a emissão de documentos fiscais ou o fluxo operacional correspondente.
- [ ] Validar os fluxos administrativos de produtos, preços, estoque, pedidos, clientes e cupons.
- [ ] Revisar as permissões e a auditoria das operações comerciais.
- [ ] Validar os relatórios de vendas, cancelamentos e reembolsos.

### Etapa 07 — Comunicação e tarefas operacionais

- [ ] Configurar o domínio próprio de e-mail e autenticação do remetente (SPF, DKIM e DMARC).
- [ ] Configurar o serviço de envio de e-mails em produção.
- [ ] Consolidar o processamento persistente de tarefas críticas, com retentativas e registro de falhas.
- [ ] Configurar a execução periódica das tarefas de expiração, conciliação e manutenção.
- [ ] Validar os e-mails de cadastro, recuperação de senha, pagamento, envio, entrega e reembolso.
- [ ] Validar os canais de contato e atendimento da loja.

### Etapa 08 — Segurança, privacidade e recuperação

- [ ] Revisar autenticação, sessões, autorização e proteção contra abuso dos fluxos críticos.
- [ ] Definir e implementar a política de verificação de e-mail das contas.
- [ ] Implementar autenticação multifator para contas administrativas.
- [ ] Revisar a exposição de credenciais, dados pessoais e informações financeiras em logs e respostas.
- [ ] Revisar dependências, uploads e configurações de segurança da aplicação.
- [ ] Consolidar as políticas de retenção e descarte de dados e registros temporários.
- [ ] Validar os fluxos de exportação, anonimização e exclusão de dados diante das obrigações de retenção comercial e fiscal.
- [ ] Configurar backups externos do banco e dos arquivos de upload.
- [ ] Garantir a recuperação segura das chaves criptográficas e configurações necessárias.
- [ ] Validar a restauração integral da loja em ambiente isolado.
- [ ] Configurar monitoramento de disponibilidade, erros, tarefas, pagamentos e backups.
- [ ] Corrigir vulnerabilidades e falhas operacionais impeditivas de lançamento.

### Etapa 09 — Finalização da experiência e do conteúdo

- [ ] Revisar a jornada de compra em desktop e dispositivos móveis.
- [ ] Corrigir o contraste insuficiente identificado na revisão de acessibilidade.
- [ ] Validar navegação por teclado, foco, formulários e tecnologias assistivas.
- [ ] Validar desempenho das páginas, imagens, catálogo e checkout.
- [ ] Revisar mensagens de erro, estados vazios e feedback das operações.
- [ ] Validar SEO, metadados, sitemap e regras de indexação.
- [ ] Revisar páginas institucionais, políticas de entrega, pagamento, trocas, devoluções, termos e privacidade.
- [ ] Validar a apresentação de preços, condições de pagamento, frete e informações comerciais.
- [ ] Preparar e revisar o catálogo inicial com fotos, descrições, variantes, medidas e estoque reais.

### Etapa 10 — Homologação final e liberação da aplicação

- [ ] Configurar ambiente de homologação equivalente à produção.
- [ ] Executar a suíte automatizada completa e corrigir regressões.
- [ ] Homologar compras de ponta a ponta com Pix e cartão em sandbox.
- [ ] Homologar falhas, abandono, concorrência, expiração, duplicidade e reembolso.
- [ ] Homologar a operação administrativa e logística de ponta a ponta.
- [ ] Executar testes de carga e segurança proporcionais à operação prevista.
- [ ] Revisar documentação técnica e procedimentos de operação e recuperação.
- [ ] Configurar domínio, HTTPS, credenciais, permissões e integrações definitivas de produção.
- [ ] Validar migrations, backup e procedimento de rollback da versão de lançamento.
- [ ] Publicar a versão candidata ao lançamento com acesso controlado.
- [ ] Executar compras reais controladas, com conciliação, cancelamento ou reembolso quando aplicável.
- [ ] Validar a recuperação operacional diante de falhas críticas.
- [ ] Corrigir todas as pendências impeditivas e repetir os testes afetados.
- [ ] Aprovar a versão final, registrar a release e liberar a aplicação para a etapa de lançamento comercial.

## 3. Evolução posterior ao lançamento

- [ ] Modularizar o `AdminController` por domínio administrativo.
- [ ] Separar responsabilidades do `OrderService` progressivamente.
- [ ] Ampliar análise estática e cobertura de testes conforme a evolução do código.
- [ ] Evoluir relatórios, automações e integrações conforme as necessidades da operação.
- [ ] Otimizar desempenho e conversão com base em métricas reais.
