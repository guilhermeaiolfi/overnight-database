# Decisões de arquitetura

## Contratos públicos

- **Escrita.** Os builders de `INSERT`, `UPDATE` e `DELETE` produzem um `PersistenceCommand` com `toCommand()`. Tanto `$builder->execute()` quanto `$db->execute($command)` passam pelo mesmo executor e devolvem `WriteResult`.
- **Nomes físicos.** O consumidor resolve nomes lógicos e conversões de campos. A biblioteca aplica o prefixo configurado para a conexão ao nome de tabela.
- **Projeção.** Em `select('id', 'name')`, as strings identificam colunas da tabela principal. `join()` e `leftJoin()` aceitam tabelas e strings. Para um alias, use `$author = $users->as('author')` antes de construir a condição. Aliases de tabela são exclusivos da leitura.
- **Condições.** `where($a, $b, 'tenant')` aplica a tag às duas condições. Use `where($a, tags: ['tenant', 'policy'])` para várias tags. Remover o último filtro de um UPDATE ou DELETE exige autorização explícita com `all()` para prosseguir sem filtro.

## Definição de tabelas

`$db->schema()->table('users')` identifica a tabela. O mesmo objeto permite criar, alterar, renomear, excluir e inspecionar sua estrutura. Tanto `exists()` quanto `$schema->hasTable('users')` fazem uma consulta mínima. Se a tabela existir, `createIfNotExists()` pula a definição inteira. Se estiver ausente, a criação inclui `IF NOT EXISTS`.

`create()` e `alter()` recebem um `TableBlueprint`. Cada declaração de coluna termina com uma ação.

| Ação | Exemplo | Contexto |
| --- | --- | --- |
| Adicionar | `$t->column('name')->string(150)->add()` | Criação e alteração |
| Redefinir | `$t->column('name')->string(250)->change()` | Alteração |
| Renomear | `$t->column('name')->rename('full_name')` | Alteração |
| Renomear e redefinir | `$t->column('name')->string(250)->rename('full_name')` | Alteração em dialeto compatível |
| Remover | `$t->column('name')->drop()` | Alteração |

Ao redefinir uma coluna, inclua o tipo completo e os modificadores que deseja manter. Para apenas renomear, omita o tipo. O [exemplo de migração](examples/employee_relationships_migration.php) mostra índices, chaves estrangeiras e criação condicional.

### Caminho até o SQL

1. O blueprint consolida a definição em `TableSchema` para criação ou `TableAlteration` para alteração. A alteração consulta os metadados existentes quando precisa localizar um índice ou chave estrangeira pelas colunas ou trocar a chave primária.
2. O compilador do dialeto recebe a estrutura tipada. Renomear e excluir tabelas usam os nomes diretamente. A antiga hierarquia de operações foi removida.
3. O compilador prepara o `DdlPlan` inteiro antes de executar a primeira instrução. Cada `DdlStatement` preserva o SQL e a indicação de operação destrutiva. Essa etapa permite detectar declarações inválidas e recursos incompatíveis com antecedência.
4. A execução envia as instruções na ordem do plano. Uma falha do banco durante a execução ainda pode deixar efeitos parciais. Em MySQL e MariaDB, o executor recusa DDL dentro de transação ativa por causa do commit implícito.

## Política de dialetos em revisão

Por enquanto, solicitar uma opção incompatível gera uma exceção. Para restringir opções a um ou mais bancos, use `forFamily(DatabaseFamily::MySQL, $callback)` ou `forFamily([DatabaseFamily::MySQL, DatabaseFamily::MariaDB], $callback)`.

Ainda está em avaliação permitir avisos para opções de posição física como `first()` e `after()`. Charset e collation podem mudar comparações e unicidade. Restrições de integridade e resultados pedidos explicitamente precisam de garantias próprias.

## Integração experimental com o ORM

O ORM mantém o comando lógico durante o planejamento. Os behaviors podem contribuir valores e solicitar campos de retorno. Depois de resolver dependências e mapear campos, o ORM constrói o `PersistenceCommand` e converte o `WriteResult` em seu próprio resultado. O protótipo ainda traduz condições entre as bibliotecas e usa o compilador de consultas do ON Data para alguns filtros coletivos.

A projeção do `PersistenceCommand` determina o trabalho de retorno. Sem projeção, o executor mantém a escrita simples. O compilador representa uma instrução SQL por vez. O executor pode capturar chaves nativamente, bloquear linhas e reler o estado final. Para `UPDATE` e `DELETE`, o ORM pode fornecer `WriteIdentity`. Para `INSERT`, o executor descobre a chave primária e os índices únicos sob demanda. A instância de `Database` mantém essas informações em cache e as invalida ao usar o construtor de esquema ou `Database::sql()`. Após DDL externo, chame `clearSchemaCache()`.

As leituras e a carga de chaves temporárias podem ser divididas. Dividir UPDATE ou DELETE altera a visibilidade entre linhas, o momento de verificação de restrições e o comportamento de gatilhos por instrução. Por isso o executor mantém uma escrita na tabela alvo e falha se não puder preservar a seleção. A transação ou o savepoint inclui a verificação do resultado. O [plano de integração](ON_DATA_HANDOFF.md) separa o retorno físico da autorização e da publicação pelo ORM.

## Pendências de implementação

- Reconstrução de tabelas SQLite para redefinir colunas, renomear com troca de tipo, mudar a chave primária e adicionar ou remover chaves estrangeiras em tabelas existentes.
- DDL e inspeção no SQL Server, incluindo o tratamento de `OUTPUT` em tabelas com triggers.
- Inspeção de índices e chaves estrangeiras no PostgreSQL.
- Upsert, `INSERT ... SELECT` e `UPDATE ... JOIN`.
- Integração no `MigrationContext` do Overnight.
