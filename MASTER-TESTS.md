# Contratos herdados do ON\Data

Origem da revisão — [overnight-data em 251502cc](https://github.com/guilhermeaiolfi/overnight-data/tree/251502cc/tests), licença MIT. A suíte executa pelo Composer desta biblioteca, sem carregar o ORM. As contagens incluem as combinações fornecidas pelos provedores de dados do PHPUnit.

## Casos portados

| Origem em `tests/` | Destino nesta biblioteca | Cobertura |
|---|---|---|
| `Database/ConnectionConfigTest` | [ConnectionConfigTest](tests/ConnectionConfigTest.php) | 2 casos de DSN, opções e prefixo. |
| `Database/Sql/PdoConnectionTest` | [PdoConnectionTest](tests/PdoConnectionTest.php) | 7 casos de tipos e streams, UTC, cursor sob demanda, transação do chamador, savepoints, encerramento inesperado e FK diferida. O teste de UTC usa uma entrada com deslocamento explícito para exercitar a conversão. |
| `Database/Sql/DialectStorageTypeTest` | [DialectStorageTypeTest](tests/DialectStorageTypeTest.php) | 94 combinações de tipos físicos nos cinco dialetos concretos. Os quatro casos do fallback ANSI não têm implementação equivalente em `AbstractDialect`. |
| `Database/Sql/DialectTest` e `SqlRuntimeFactoryTest` | [DialectContractTest](tests/DialectContractTest.php) | 14 casos de versão, desativação de retorno, nomes qualificados, parâmetros, paginação e funções temporais. O SQL Server usa `DATEPART` para as partes de data. |
| `Database/Sql/SqlRuntimeFactoryTest`, `SqlQueryExecutionTest`, `SqlCommandExecutorTest`, `SqlCommandExecutorGeneratedValuesTest`, `SqlFunctionCompilationTest` e `Query/{ConditionList,TagSet}Test` | [PhysicalQueryContractTest](tests/PhysicalQueryContractTest.php) | 11 casos adaptados à API de tabelas físicas. Cobrem precisão decimal, nomes físicos, aliases com ponto, expressões parametrizadas, agregações, nulos, janelas, correlação, escrita ignorada, tags e metadados. |
| `Database/Schema/{SqliteSchemaEndToEnd,RegistrySchemaBuilder,SqlServerUnsupported,DefinitionSchemaExtensions,SchemaBuilder}Test` | [PhysicalSchemaContractTest](tests/PhysicalSchemaContractTest.php) | 5 casos de introspecção, limite de nomes, dialeto sem suporte, escala inválida e alteração sem perda dos dados. O gerador mantém a convenção de nomes curtos da própria biblioteca. |

Esses 133 casos combinam testes diretos e adaptações. Uma linha do provedor de tipos conta como um caso. As provas abaixo já cobriam outros comportamentos ou acompanharam a integração do protótipo.

## Cobertura complementar

- [Consulta e escrita](tests/QueryAndWriteTest.php), [transações](tests/ConnectionAndTransactionTest.php), [falhas transacionais](tests/TransactionFailureTest.php) e [defaults](tests/InsertDefaultsTest.php) verificam o comportamento dos builders, as proteções de escrita e os resultados físicos.
- [Consultas compostas](tests/SelectCompositionTest.php) e [cenários comuns ao SQLite e MySQL](tests/NestedSelectContract.php) exercitam ranking por grupo, tabelas derivadas, subconsultas, cópia, escopo de reescrita e rejeição de ciclos. O [teste MySQL](tests/MySqlIntegrationTest.php) requer DSN explícito.
- [DDL](tests/DialectCompilationTest.php), [inspeção](tests/SchemaAndIntrospectionTest.php) e [migração](tests/EmployeeMigrationAcceptanceTest.php) cobrem o contrato de schema disponível. Os testes de SQL Server, PostgreSQL e MariaDB são de compilação ou detecção de capacidades. Eles não demonstram execução nesses servidores.

## Limites

`DataRuntime`, `QueryScopeExecution` e os cenários de `SqlJoinExecution` que escolhem loaders, deduplicam identidades, conhecem relações, montam projeções ou aplicam escopos continuam no ON\Data. O mesmo vale para o mapeamento de campos, os codecs, as funções de aplicação, a resolução de referências e a atribuição dos valores retornados a um objeto.

Os testes de sincronização por diff, reconstrução automática e reversão de schemas exigem APIs que este pacote não oferece. O DDL testado é o do builder explícito. As provas de consultas com tabela qualificada não garantem suporte a schemas arbitrários na introspecção. A seleção de testes tampouco implica equivalência integral entre os dois pacotes.
