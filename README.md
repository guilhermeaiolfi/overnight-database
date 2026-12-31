# overnight-database

Camada PHP (`>= 8.3`) independente de banco de dados para consultas, mutações de dados e migrações de schema, sem dependência de ORM, Registry ou framework.

## Instalação

O pacote ainda **não foi publicado no Packagist**. Para usar localmente neste repositório:

```bash
composer install
```

Para consumir em outro projeto PHP via repositório local `path` no `composer.json`:

```json
{
    "repositories": [
        {
            "type": "path",
            "url": "../ondatabase"
        }
    ],
    "require": {
        "guilhermeaiolfi/overnight-database": "dev-main"
    }
}
```

## Uso rápido

### Conexão, SQL parametrizado e transações

```php
use ON\Database\ConnectionConfig;
use ON\Database\Database;

// SQLite em memória (com PRAGMA foreign_keys = ON por padrão)
$db = Database::sqliteMemory(tablePrefix: 'app_');

// Ou via PDO / ConnectionConfig
$db = Database::connect(new ConnectionConfig(
    dsn: 'mysql:host=127.0.0.1;dbname=app;charset=utf8mb4',
    username: 'root',
    password: 'secret',
    tablePrefix: 'app_',
));

// Transações (com savepoints em chamadas aninhadas)
$db->transaction(static function () use ($db): void {
    $db->sql('INSERT INTO app_logs (message) VALUES (?)', ['started']);
});
```

`transaction()` devolve o resultado do callback após confirmar o commit ou concluir o savepoint. Quem precisa abrir uma transação de nível externo deve exigir `isInTransaction() === false` antes da chamada. Se o PDO devolver `false` na abertura, o callback é ignorado e `TransactionException::$indeterminate` vale `false`.

Se o callback ou o commit lançar e a reversão for confirmada, `transaction()` relança a mesma exceção. Se o PDO devolver `false` no commit e a reversão for confirmada, a operação lança `TransactionException` com `indeterminate === false`.

`TransactionException` tem `indeterminate === true` quando o resultado é incerto. Isso inclui a perda da confirmação do commit com a transação já encerrada, o encerramento inesperado da transação pelo callback e falhas ao tentar reverter ou consultar se a transação ainda está ativa durante a recuperação. `getPrevious()` guarda a causa inicial, quando houver, e `$exception->rollbackFailure` guarda o erro da reversão ou da consulta de estado, quando houver. Verifique o estado persistido antes de repetir a operação.

Um resultado indeterminado em um savepoint impede o commit da transação externa gerenciada pela mesma conexão, mesmo que o callback externo capture a exceção. Se o chamador abriu a transação diretamente no PDO, cabe a ele encerrá-la com segurança. Em MySQL/MariaDB, o `SchemaBuilder` lança `SchemaException` antes de emitir DDL quando `isInTransaction() === true` para evitar commits implícitos.

O método `DatabaseFamily::is()` compara os bancos indicados de forma exata. Use `$family->is(DatabaseFamily::MySQL)` para MySQL e `$family->is(DatabaseFamily::MySQL, DatabaseFamily::MariaDB)` quando a regra valer para ambos.

Os drivers PDO traduzem violações de unicidade reconhecidas em `UniqueConstraintViolation`, uma subclasse de `QueryExecutionException`. A exceção preserva o SQL, os parâmetros e o erro original em `getPrevious()`.

Para conferir os valores de uma escrita dentro da transação, use `$db->dialect()->getWriteReadback()->fetch($query)`. O dialeto escolhe a leitura apropriada. MySQL e MariaDB precisam de uma leitura com bloqueio para evitar um snapshot anterior. O PostgreSQL aceita `FOR UPDATE`, mas não exige esse bloqueio para conferir a própria escrita. A confirmação de uma linha concorrente após um INSERT duplicado exige um tratamento separado.

### Consultas e mutações em tabela física

```php
$users = $db->table('users');
$posts = $db->table('posts');
$dynamicCol = 'role';

// Leitura fluente: strings ('id', 'email') qualificam automaticamente na tabela principal,
// propriedades mágicas ($t->id) e campo dinâmico ($t->field($name)) funcionam em conjunto
$active = $users->select('id', 'email', $users->field($dynamicCol))
    ->where($users->active->eq(true))
    ->where($users->tenant_id->eq(42), 'scope:tenant') // tag opcional final
    ->orderBy($users->id->desc())
    ->limit(20)
    ->fetchAll();

// JOIN aceitando Table diretamente (sem aliases explícitos, preservando prefixo e desambiguando colunas homônimas)
$feed = $posts->select('id', 'title', $users->email->as('author_email'))
    ->join($users, $posts->user_id->eq($users->id))
    ->fetchAll();

// Self-join com aliases explícitos
$e = $db->table('employees', 'e');
$m = $db->table('employees', 'm');
$org = $e->select('id', 'name', $m->name->as('manager_name'))
    ->leftJoin($m, $e->manager_id->eq($m->id))
    ->fetchAll();

// Remoção de filtros por tag ou prefixo
$query = $users->select()->where($users->deleted_at->isNull(), 'scope:soft_delete');
$query->withoutTag('scope:soft_delete');

// Existência e contagem
$exists = $users->select()->where($users->id->eq(10))->exists();
$total  = $users->select()->where($users->active->eq(true))->count();
```

Notas importantes sobre leitura:
- `count()` ignora `orderBy()`, `limit()` e `offset()` (conta o total de linhas correspondentes aos filtros).
- Em MySQL/MariaDB, `select()->distinct()->join(...)->count()` sobre tabelas com colunas homônimas falha na subconsulta (`Duplicate column name`) porque `SELECT DISTINCT *` mantém nomes repetidos. Nesses casos, projete explicitamente com aliases:
  ```php
  $posts->select($posts->id, $users->id->as('author_id'))
      ->distinct()
      ->join($users, $posts->user_id->eq($users->id))
      ->count();
  ```
- `limit(0)` é preservado em `exists()` (`false`) e `fetchOne()` (`null`).
- Aliases de tabela (`$db->table('users', 'u')`) são suportados apenas em `SELECT` (incluindo `JOIN`s). Tentar chamar `insert()`, `update()` ou `delete()` em um handle com alias lança `UnsupportedOperationException`.

### Leitura com bloqueio

`fetchAllForUpdate()` exige uma transação ativa e executa `SELECT ... FOR UPDATE`. No PostgreSQL e com InnoDB, as linhas selecionadas ficam bloqueadas até o fim da transação. Faça a escrita dependente dessa leitura na mesma conexão, antes de sair do callback.

```php
$db->transaction(static function () use ($users): void {
    $filter = $users->id->eq(10);
    $rows = $users->select('credits')->where($filter)->fetchAllForUpdate();
    if ($rows !== [] && $rows[0]['credits'] > 0) {
        $users->update(['credits' => $rows[0]['credits'] - 1])->where($filter)->execute();
    }
});
```

O bloqueio vale só para essa execução do SELECT. Use uma tabela física e suas colunas, sem JOIN, DISTINCT, agrupamento ou HAVING. O compilador aceita PostgreSQL, MySQL e MariaDB. No MySQL e no MariaDB, o mecanismo da tabela determina a duração e o alcance dos bloqueios. No MyISAM, outras conexões podem escrever entre statements e o rollback deixa as escritas feitas na tabela. Uma leitura vazia pode permitir inserções concorrentes, dependendo do isolamento e dos índices. [MySQL: leituras com bloqueio](https://dev.mysql.com/doc/refman/8.0/en/innodb-locking-reads.html) · [MySQL: MyISAM](https://dev.mysql.com/doc/refman/8.0/en/myisam-storage-engine.html)

### Subconsultas, tabelas derivadas e janelas

Para buscar os dois primeiros resultados por participante, atribua posições na consulta interna e filtre na consulta externa. O segundo critério de ordenação resolve empates.

```php
use ON\Database\Query\Condition\ExistsCondition;
use ON\Database\Query\Expr;
use ON\Database\Query\Expression\WindowExpr;

$scores = $db->table('scores', 's');
$rank = new WindowExpr('ROW_NUMBER', [$scores->owner_id], [
    $scores->points->desc(),
    $scores->id->asc(),
]);
$ranked = $scores->select($scores->id, $scores->owner_id, $rank->as('position'));
$rows = $ranked->asSource('page')
    ->where(Expr::column('position')->lte(2))
    ->orderBy('owner_id', 'position')
    ->fetchAll();

$users = $db->table('users', 'u');
$entries = $scores->select($scores->id)->where($scores->owner_id->eq($users->id));
$participants = $users->select($users->id)->where(new ExistsCondition($entries));
```

`asSource()` exige um alias e copia a consulta interna. O prefixo da conexão se aplica às tabelas físicas. O alias da derivada permanece intacto. Para usar `IN` e `NOT IN`, passe uma lista ou um `SelectBuilder` a `in()` e `notIn()`. `TupleExpr` representa uma chave de várias colunas. `SubqueryExpr` coloca uma subconsulta na posição de um valor. Cabe ao chamador projetar a quantidade correspondente de colunas e limitar o resultado escalar a uma linha. Use consultas da mesma conexão e dialeto.

`WindowExpr` aceita `ROW_NUMBER`, `RANK` e `DENSE_RANK`. `FunctionExpr` aceita as [funções predefinidas](src/Query/Expression/FunctionExpr.php), incluindo `COUNT` sem argumentos para `COUNT(*)`. A comparação de tuplas requer suporte do banco. No SQL Server o compilador recusa tuplas e exige ordenação nas funções de classificação.

### Cópia e reescrita opcional

`copy()` isola os builders aninhados das alterações posteriores no original. As condições preservam tags e metadados. O [ExprRewriter](src/Query/ExprRewriter.php) permite substituir folhas na cópia. Uma regra aplicada ao escopo externo não altera automaticamente as colunas internas de uma subconsulta, mesmo que os aliases coincidam.

```php
use ON\Database\Query\ExprRewriter;
use ON\Database\Query\Expression\ColumnExpr;
use ON\Database\Query\Expression\ValueExpressionInterface;

$active = $users->active->eq(true);
$author = $users->as('author');
$asAuthor = new ExprRewriter(
    leaf: static fn (ValueExpressionInterface $v) =>
        $v instanceof ColumnExpr && $v->qualifier === 'u' ? $author->field($v->name) : $v,
);
$query = $author->select()->where($asAuthor->condition($active));
```

A opção `subquery` recebe cada builder aninhado, inclusive a fonte derivada. Ao fornecê-la, o chamador decide se copia, altera ou compartilha esse builder. A visita isolada de uma condição mantém subconsultas por referência quando não há callback. A cópia do builder as isola por padrão. SQL bruto permanece opaco. Extensões desconhecidas são preservadas por referência na cópia comum e recusadas na visita estrita. Uma referência cíclica entre consultas falha com `LogicException`.

### Escrita unificada e proteção contra mutações sem filtro

Para criar uma linha inteiramente preenchida pelo banco, use `$db->execute(\ON\Database\Query\Write\PersistenceCommand::insertDefaults('notes'))`. O argumento opcional `returning` aceita colunas físicas. O método `insert()` continua recusando um mapa vazio.

Todas as mutações (`insert`, `update`, `delete`) passam pelo `SqlWriteExecutor` e devolvem `WriteResult`.

```php
// INSERT
$inserted = $users->insert([
    'name' => 'Ana',
    'active' => true,
])->execute(); // WriteResult(affectedRows, generatedId, rows)

// UPDATE exige filtro efetivo
$users->update(['active' => false])
    ->where($users->id->eq(10))
    ->execute();

// DELETE sem filtro (ou após remover todas as tags, ou com predicado vazio notIn([]))
// lança UnsafeWriteException antes de compilar SQL.
// Mutação coletiva total exige opt-in explícito:
$users->delete()->all()->execute();
```

### Retorno de escritas individuais e coletivas

```php
$result = $db->table('images')
    ->where('news_id', 10)
    ->delete()
    ->returning('id', 'status', 'path')
    ->execute();

$notes = $db->table('notes');
$command = $notes->update(['state' => 'done'])
    ->where($notes->state->eq('open'))
    ->returning('state', 'stamp')
    ->toCommand();
$result = $db->execute($command);
```

O builder e `Database::execute()` usam a mesma execução. O DELETE devolve os valores anteriores das linhas removidas. INSERT e UPDATE devolvem os valores armazenados após os gatilhos imediatos. `rows` contém apenas a projeção física pedida ou a linha inteira com `'*'`. A ordem das linhas é livre. Inclua as chaves para correlacionar linhas. Os resultados dentro de uma transação são provisórios até o commit.

Sem projeção, a escrita segue em uma instrução, sem ler o esquema nem abrir transação ou savepoint. `toSql()` continua compilando apenas SQL nativo e pode recusar uma projeção que `execute()` consegue atender em várias instruções.

Quando precisa de uma chave, a biblioteca consulta a chave primária da tabela, respeitando o prefixo e o esquema. Se o mapeamento já conhece uma chave única, forneça os metadados no comando para evitar essa consulta. Exemplo com chave composta:

```php
use ON\Database\Query\Write\WriteIdentity;

$command = $command->withIdentity(new WriteIdentity(['tenant_id', 'number']));
$result = $db->execute($command);
```

Use `new WriteIdentity(['id'], autoIncrement: true)` se `lastInsertId()` identifica a chave simples gerada. A declaração garante uma tabela transacional e uma chave única, não nula e estável, inclusive em gatilhos. Os componentes devem ser inteiros ou strings em formato de armazenamento. Não reutilize identidades nem altere o esquema durante a operação. A biblioteca recusa atribuições à chave no UPDATE e reverte a escrita se a releitura não confirmar todas as identidades. Uma troca de registros que reutilize as mesmas chaves não é detectável. Tabelas temporárias que ocultam tabelas permanentes exigem metadados explícitos.

- DELETE usa `RETURNING` ou `OUTPUT DELETED` quando disponível, sem descobrir chaves. O fallback captura os valores sob bloqueio e exige que a contagem removida coincida com a seleção.
- INSERT aceita uma linha ou `insertDefaults()`. Captura a chave pelo retorno nativo, por valores fornecidos ou por uma identidade gerada confiável. Não infere intervalos de IDs. Para chaves compostas geradas sem retorno nativo, forneça outra chave única conhecida.
- UPDATE obtém as chaves pelo retorno nativo no SQLite ≥ 3.35, PostgreSQL e SQL Server. O SQL Server restringe `OUTPUT` em tabelas com gatilhos habilitados. SQLite antigo sem retorno de UPDATE ou DELETE não oferece o bloqueio exigido pelo fallback.
- No MySQL e MariaDB, UPDATE usa `SELECT ... FOR UPDATE` mesmo quando o dialeto aceita a sintaxe mas omite correspondências inalteradas. O DELETE sem retorno nativo usa o mesmo bloqueio. Exige InnoDB, filtros repetíveis sobre a própria linha e atribuições simples ou expressões determinísticas aceitas pelo validador. SQL livre, subconsultas e filtros externos são recusados. Os filtros originais e as chaves bloqueadas limitam a escrita, inclusive em READ COMMITTED. A releitura do UPDATE usa bloqueio e as chaves, pois o filtro inicial pode ter mudado.
- `matchedRows` conta as linhas confirmadas em UPDATE e DELETE com projeção. `affectedRows` preserva a contagem do driver, inclusive com `FOUND_ROWS`. Um UPDATE sem mudança pode ter `affectedRows = 0` e ainda devolver linhas.
- A operação composta usa transação ou savepoint. As releituras usam lotes de até 900 parâmetros para chaves usuais. Há uma única escrita na tabela alvo. Se as chaves adicionais ultrapassarem 65.535 parâmetros no MySQL, o executor carrega os pares ou tuplas em lotes numa tabela temporária InnoDB e a remove em `finally`. São necessários privilégios e configuração de replicação compatíveis com `CREATE TEMPORARY TABLE ... AS SELECT`. Uma recusa do servidor interrompe a operação. MariaDB recusa o excesso antes da escrita. O comando original precisa caber sozinho nos limites do driver. O resultado e as chaves ficam em memória.

`readBackBy()` permanece para compatibilidade. Os métodos individuais abaixo continuam disponíveis para contratos específicos, como pós-condições ou várias chaves alternativas. Veja também o [contrato proposto para ON\Data](ON_DATA_HANDOFF.md).

Para exigir que todas as linhas ainda satisfaçam um filtro após o UPDATE, use `$update->readBackBy('id')->requiring($conditions)`. Passe uma `ConditionList` ou uma função que devolve essa lista. A função só é chamada se houver chaves, uma vez após a escrita e antes do primeiro lote de releitura. O filtro inicial continua valendo somente para a seleção e a escrita.

Se alguma linha ficar fora do filtro final, a operação reverte o UPDATE e lança `ReadbackConditionException`. Só nesse caso é feita uma consulta adicional das chaves ausentes para distinguir a perda de visibilidade de uma mudança de identidade. Uma chave que desapareceu continua causando `UnsafeWriteException`. Nenhum resultado parcial é publicado.

Quando um INSERT usa `RETURNING`, `WriteResult::$generatedId` vem da coluna de identidade retornada, que por padrão é `id`. Se `returning()` omitir essa coluna, `generatedId` será `null` mesmo que o executor precise de `lastInsertId()` internamente para reler a linha. Para uma chave com outro nome físico, informe `generatedIdColumn` ao criar o comando.

```php
use ON\Database\Query\Write\PersistenceCommand;

$result = $db->execute(PersistenceCommand::insert(
    'notes',
    ['title' => 'Rascunho'],
    returning: ['note_key'],
    generatedIdColumn: 'note_key',
));
```

`insertDefaults()` aceita o mesmo argumento. Em um INSERT sem `RETURNING`, o executor consulta `lastInsertId()` após uma escrita bem-sucedida. Passe `generatedIdColumn: null` para dispensar essa busca quando não houver projeção.

### INSERT individual e retorno do estado final

Use `Database::executeInsert($command, $uniqueKeys, $autoIncrement, $sequence)` com `PersistenceCommand::insert()` ou `insertDefaults()`. Informe as chaves únicas declaradas como listas de nomes físicos, com a chave primária primeiro. Os valores de chave fornecidos devem ser escalares já convertidos para os tipos de armazenamento. A chave escolhida para a releitura deve identificar a linha durante toda a operação, inclusive após os gatilhos.

```php
$insert = PersistenceCommand::insert(
    'notes',
    ['slug' => 'rascunho'],
    returning: ['note_key', 'db_stamp'],
    generatedIdColumn: 'note_key',
);
$created = $db->executeInsert($insert, [['note_key'], ['slug']], autoIncrement: true);
```

Inclua em `returning` todas as colunas físicas necessárias, inclusive a chave primária a recuperar. `'*'` devolve a linha completa. Passe `generatedIdColumn: null` se a chave foi informada ou se ela é composta. Use `autoIncrement: true` somente quando `lastInsertId()` identifica a chave primária simples gerada por esse INSERT no driver em uso.

Quando o driver recupera a chave gerada por uma sequência nomeada, informe `sequence: 'notes_id_seq'`. No fallback, a sequência habilita `lastInsertId($sequence)` mesmo com `autoIncrement: false`. O SQLite aceita o retorno `'0'` como a chave inteira `0`. MySQL e MariaDB descartam `'0'` como ausência de identidade gerada.

- Uma projeção vazia executa somente o INSERT e devolve a contagem de linhas. Quando a projeção pede apenas a identidade gerada, o retorno nativo ou `lastInsertId()` pode dispensar o SELECT. Uma chave textual gerada por padrão ou gatilho pode ser obtida pelo retorno nativo ou pela releitura com outra chave única conhecida.
- Havendo outros campos na projeção, a releitura por chave obtém os valores após os gatilhos imediatos, inclusive no SQLite com `RETURNING`. MySQL e MariaDB usam uma releitura `FOR UPDATE`. O SQL Server pode usar a chave fornecida ou `lastInsertId()` para evitar `OUTPUT` quando o banco restringe seu uso com gatilhos.
- Um conflito ignorado pelo dialeto devolve zero linhas afetadas, `rows` vazio e `generatedId = null`. Se faltar uma chave confiável para o fallback, a operação é recusada assim que isso puder ser verificado. Se a releitura encontrar zero ou várias linhas, a escrita é revertida em tabelas transacionais. Operações com retorno usam transação própria ou savepoint em uma transação ativa.

### Inserir ou confirmar uma linha existente

Use `executeInsertOrMatch()` para garantir a existência de uma linha sem alterar dados já gravados. Informe somente as colunas físicas de comparação. A combinação deve ser estável, ter valores escalares finitos e não nulos e identificar uma única linha por uma restrição do banco. Os demais valores só se aplicam à inserção.

```php
$user = PersistenceCommand::insert('users', ['email' => 'alice@example.org', 'username' => 'bob'], ['id', 'username']);
$result = $db->executeInsertOrMatch($user, ['email']);
```

Se o e-mail for de Alice e o nome de usuário pertencer a Bob, a operação retorna os dados de Alice e mantém as duas linhas intactas. Se o e-mail não existir, o erro de duplicidade é propagado. Se várias linhas corresponderem, a operação falha. O INSERT comum continua estrito.

Uma inserção afeta uma linha. Uma correspondência existente tem `affectedRows` igual a zero e `matchedRows` igual a um. Nos dois casos, `rows` contém somente a projeção solicitada. Sem projeção, `rows` fica vazio. Solicite as próprias colunas de comparação se precisar da grafia ou dos tipos armazenados. Para obter a chave gerada, inclua a coluna na projeção. Sem RETURNING nativo, a leitura usa as colunas de comparação.

Não use esta operação com gatilhos que alteram as colunas de comparação ou geram violações de unicidade em outras tabelas. Alguns drivers não identificam a tabela de origem do erro.

A operação exige transações e savepoints. SQLite pode confirmar uma chave exata sem releitura quando não há projeção. MySQL, MariaDB e PostgreSQL usam leitura com bloqueio. No MariaDB com `innodb_snapshot_isolation` ativo, ou no PostgreSQL com isolamento de snapshot, uma inserção concorrente pode causar erro em vez de uma confirmação. Se a linha sumir ou não estiver visível, o erro é propagado. A operação recusa SQL Server porque o caminho atual não garante o bloqueio necessário.

### UPDATE por chave e releitura do estado final

Em uma transação ativa, `Database::executeUpdateByKey($command, $key, $postConditions)` acrescenta a chave aos filtros do `PersistenceCommand::update()` e executa a escrita. Passe um mapa não vazio de colunas físicas para valores escalares já convertidos e compatíveis com os tipos das colunas. A chave deve ser única na tabela e manter a identidade durante a operação. Atribuições diretas a colunas da chave são recusadas. Um resultado com mais de uma linha lança `UnsafeWriteException`. Deixe a exceção encerrar a transação para reverter eventuais alterações quando o mecanismo oferecer rollback.

`WriteResult::$matchedRows` indica se o UPDATE encontrou a linha (0 ou 1). `affectedRows` é a contagem nativa do driver. O MySQL e o MariaDB podem devolver `matchedRows = 1` e `affectedRows = 0` quando o valor fica igual. Ao executar diretamente um `PersistenceCommand`, `matchedRows` é `null`.

`returning` aceita os nomes físicos das colunas ou `'*'`. Havendo correspondência e projeção, a releitura usa a chave e as `postConditions`, avaliadas após o UPDATE e seus gatilhos imediatos. Os filtros anteriores são usados na escrita. Se a chave sumir ou as pós-condições falharem, `matchedRows` permanece 1 e `rows` fica vazio. Uma projeção vazia dispensa a releitura e exige pós-condições vazias ou omitidas.

- SQLite, PostgreSQL e SQL Server executam o UPDATE direto e fazem uma leitura adicional quando há correspondência e projeção. A contagem depende do UPDATE principal. Um gatilho que suprima a operação pode produzir zero mesmo quando a linha satisfaz o filtro. No SQL Server, a sessão e os gatilhos precisam disponibilizar ao PDO a contagem do UPDATE principal. Use tabelas físicas com gatilhos que preservem a identidade da linha. [SQLite: contagem de escritas](https://www.sqlite.org/c3ref/changes.html) · [PostgreSQL: contagem de UPDATE](https://www.postgresql.org/docs/current/sql-update.html#SQL-UPDATE-OUTPUTS) · [Microsoft: PDOStatement::rowCount](https://learn.microsoft.com/en-us/sql/connect/php/pdostatement-rowcount)
- No MySQL e no MariaDB, o fluxo padrão usa uma pré-leitura `FOR UPDATE`, um UPDATE com os filtros originais e a chave, e uma releitura `FOR UPDATE` quando solicitada. A pré-leitura exige filtros repetíveis sobre a linha alvo. SQL bruto nos filtros, subconsultas e expressões que consultem dados externos ou variem entre statements são recusados. A repetibilidade também depende da definição das colunas usadas. A releitura com bloqueio obtém a versão atual da linha alvo conforme o isolamento do banco. Subconsultas em pós-condições seguem o isolamento de suas próprias leituras. Versões do MariaDB com `innodb_snapshot_isolation` ativo podem devolver conflito ao tentar bloquear uma versão alterada desde o snapshot. O erro do banco é propagado. [MySQL: releitura sob REPEATABLE READ](https://dev.mysql.com/doc/refman/8.0/en/innodb-consistent-read.html) · [MySQL: bloqueio e subconsultas](https://dev.mysql.com/doc/refman/8.0/en/innodb-locking-reads.html)
- Para conexões MySQL e MariaDB não persistentes criadas com `Database::connect()` e `ConnectionConfig::options` contendo `PDO::MYSQL_ATTR_FOUND_ROWS => true`, o driver informa as correspondências do UPDATE. Nesse caso a biblioteca usa somente o UPDATE e a releitura opcional. Os filtros do UPDATE são avaliados uma vez e podem usar subconsultas. O modo padrão se aplica a PDOs externos e conexões persistentes, para os quais a opção efetiva pode depender de como a conexão foi aberta.
- No MyISAM, operações concorrentes podem alterar, remover ou substituir a linha entre os statements. O UPDATE continua condicionado à chave e aos filtros, mas a contagem obtida da pré-leitura e a linha relida podem refletir momentos distintos. O rollback também deixa a alteração aplicada. [MySQL: bloqueios de tabela](https://dev.mysql.com/doc/refman/8.0/en/lock-tables.html)

### DELETE por chave com retorno

Use `Database::executeDeleteByKey($command, $key)` com `PersistenceCommand::delete()` e uma projeção `returning` explícita de nomes físicos ou `'*'`. Passe um mapa de colunas físicas de uma chave única para valores escalares já convertidos. A chave é acrescentada aos filtros do comando. `affectedRows` e `matchedRows` indicam se a linha foi removida. Quando a remoção é confirmada, `rows` contém os valores anteriores. Quando nenhuma linha é removida, `rows` fica vazio.

```php
$delete = PersistenceCommand::delete('notes', returning: ['slug', 'db_stamp']);
$removed = $db->executeDeleteByKey($delete, ['note_key' => 42]);
```

O executor usa `RETURNING` ou `OUTPUT` quando disponível. O fallback faz uma pré-leitura com `FOR UPDATE` e aplica a mesma chave e os mesmos filtros no DELETE. Essa pré-leitura exige os filtros repetíveis descritos para o UPDATE por chave. A operação usa uma transação própria ou um savepoint em uma transação ativa. Se a chave corresponder a várias linhas, o executor lança `UnsafeWriteException`. Use um mecanismo transacional, como InnoDB, para manter o bloqueio e permitir a reversão da escrita.

### Schema, DDL e inspeção após DDL

Uma única forma de declarar tabelas, colunas, índices e chaves estrangeiras via `$db->schema()->table('...')`:

```php
use ON\Database\DatabaseFamily;
use ON\Database\Schema\ForeignKeyAction;

$schema = $db->schema();
$employees = $schema->table('employee_relationships');

$employees->createIfNotExists(static function ($t): void {
    $t->column('id')->int()->autoIncrement()->primary()->add();
    $t->column('user_id')->int()->index()->add();
    $t->column('employment_type')->string(50)->add();
    $t->column('active')->bool()->default(true)->index()->add();
    $t->column('left_on')->date()->nullable()->add();
    $t->column('document_number')->string(120)->nullable()->add();
    $t->column('createdon')->datetime()->add();
    $t->column('modifiedon')->datetime()->nullable()->add();

    $t->foreignKey('user_id')
        ->references('users', 'id')
        ->onDelete(ForeignKeyAction::CASCADE)
        ->add();

    // Escopo explícito por família (genérico para qualquer dialeto)
    $t->forFamily([DatabaseFamily::MySQL, DatabaseFamily::MariaDB], static function ($m): void {
        $m->engine('InnoDB')
          ->charset('utf8mb4')
          ->collation('utf8mb4_unicode_ci');
    });
});

// Inspeção prefix-aware e sempre atualizada após DDL
// exists() / hasTable() usam SQL mínimo sem introspecção completa; inspect() retorna ?TableSchema
$parentCol = $schema->table('acl_resources')->hasColumn('parent_id') ? 'parent_id' : 'parent';

// ALTER usa exatamente a mesma API de colunas, com ação terminal explícita: add(), change(), rename(), drop()
$employees->alter(static function ($t): void {
    $t->column('notes')->text()->nullable()->add();
    $t->column('department')->string(120)->nullable()->add();
    $t->column('left_on')->drop();
    $t->index('department')->name('idx_emp_department')->add();

    // Renome com troca de tipo escopado a MySQL/MariaDB (SQLite suporta apenas rename sem troca de tipo)
    $t->forFamily([DatabaseFamily::MySQL, DatabaseFamily::MariaDB], static function ($m): void {
        $m->column('document_number')->string(255)->nullable()->rename('hiring_doc');
    });
});

$employees->rename('employees');
$schema->table('employees')->drop(ifExists: true);
```

> **Tipos históricos exatos:** `float()` portátil compila para `DOUBLE` no MySQL. Quando uma migração histórica precisar de um tipo SQL exato (como `FLOAT` ou `LONGTEXT`), use `->raw(...)`: `$t->column('ratio')->raw('FLOAT')->nullable()->add()` ou `$t->column('body')->raw('LONGTEXT')->nullable()->add()`.

## Política provisória de dialetos e limites da v1

- **Default provisório para opções fora do dialeto** (decisão definitiva pendente em [DESIGN_DECISIONS.md](DESIGN_DECISIONS.md)): quando uma opção específica de dialeto (`engine`, `charset`, `collation`, `after()`, `first()`) não puder ser honrada pelo dialeto ativo, o compilador lança `UnsupportedDialectException`. Use `forFamily(DatabaseFamily|array $families, callable $callback)` para migrações multi-banco.
- **Operações que afetam integridade:** `ignoreConflictOn()` em MySQL/MariaDB/SQL Server e planos de retorno sem garantias suficientes lançam `UnsupportedOperationException` (nunca emitem `INSERT IGNORE` silencioso).
- **Cobertura por banco na v1:**
  - **SQLite:** execução real em memória (CRUD, transações, DDL suportado, inspeção, FK cascade). Operações DDL não suportadas nativamente sem rebuild (`ALTER COLUMN`, `ADD/DROP FOREIGN KEY` via `ALTER TABLE`, `CHANGE PRIMARY KEY`, `RENAME COLUMN` com troca de tipo) lançam `UnsupportedDialectException`.
  - **MySQL / MariaDB:** compilação SQL completa para migrações (incluindo `ENGINE`, `CHARSET`, `COLLATE`, `RENAME TABLE`, `CHANGE COLUMN`, `FIRST`/`AFTER`, PK/FK/índices), introspector via `INFORMATION_SCHEMA`, e guarda contra DDL em transação ativa.
  - **PostgreSQL:** compilação SQL de consultas, escritas (`RETURNING`, `ON CONFLICT DO NOTHING`) e DDL principal + introspector básico.
  - **SQL Server:** compilação SQL de consultas (`OFFSET ... FETCH`) e escritas (`OUTPUT INSERTED/DELETED`); compilação DDL e introspector ainda não implementados (`UnsupportedDialectException`).

## Compatibilidade de dados e nomes físicos

O [mapa de testes do master](MASTER-TESTS.md) registra os contratos de origem e as adaptações desta biblioteca.

- Parâmetros `DateTimeInterface` passados diretamente ao PDO são convertidos para UTC, sem alterar o objeto de origem. Para preservar horário civil local, passe uma string já formatada. Streams usam `PDO::PARAM_LOB`.
- Para colunas decimais novas no SQLite, o tipo físico é `TEXT`. Envie uma string decimal para conservar todos os dígitos e zeros finais. Ordenações sem conversão são lexicográficas. Uma conversão SQL para número pode perder precisão. Não há migração automática de colunas existentes.
- `StorageType::decimal(8)` conserva a precisão sem inventar uma escala. Sem precisão, PostgreSQL gera `NUMERIC`, MySQL e MariaDB geram `DECIMAL(10, 2)` e SQL Server gera `DECIMAL(18, 2)`. O atalho `ColumnBuilder::decimal()` continua com precisão 10 e escala 2 por padrão.
- Em consultas e mutações, `app.users` com o prefixo `on_` identifica `app.on_users`. Use aliases distintos para tabelas homônimas em schemas diferentes. Pontos em aliases ou nomes de colunas permanecem parte do identificador.
- Com PDO, a detecção de `INSERT RETURNING` considera a versão do SQLite e do MariaDB. A configuração explícita `insertReturning` tem precedência nesses drivers. SQL Server também aceita a desativação de `OUTPUT` no INSERT.
- No MariaDB, o dialeto habilita `RETURNING` de tabela única por operação. As versões mínimas detectadas são 10.0.5 para DELETE, 10.5.0 para INSERT e 13.0.1 para UPDATE. O suporte à sintaxe não garante a contagem de correspondências. No MariaDB 13.0.2, um UPDATE que repete o valor existente pode devolver zero linhas mesmo com `FOUND_ROWS`. O executor comum usa bloqueio para distinguir esse caso de uma chave ausente. Consulte [MDEV-5092](https://jira.mariadb.org/browse/MDEV-5092) e [MDEV-41113](https://jira.mariadb.org/browse/MDEV-41113).
- Nomes gerados para índices e chaves estrangeiras com mais de 63 bytes recebem um sufixo determinístico. Nomes explícitos e os nomes curtos existentes não mudam.

## Executando testes, análise estática e demonstração

```bash
composer test
composer analyse
composer demo
```

> **Sobre a demonstração (`composer demo`):** o `down()` de [examples/employee_relationships_migration.php](examples/employee_relationships_migration.php) pressupõe que a tabela `employee_relationships` e o recurso ACL `module:employee` pertencem à própria migração, removendo apenas esses registros e preservando linhas alheias (como `module:finance`).

### Teste opcional de integração MySQL

O teste [tests/MySqlIntegrationTest.php](tests/MySqlIntegrationTest.php) é pulado automaticamente quando `ON_DATABASE_TEST_MYSQL_DSN` não está definido. Para executá-lo contra um servidor MySQL/MariaDB de teste (usa prefixo único por execução e limpa as próprias tabelas ao final):

```powershell
$env:ON_DATABASE_TEST_MYSQL_DSN = "mysql:host=127.0.0.1;dbname=test_db;charset=utf8mb4"
$env:ON_DATABASE_TEST_MYSQL_USER = "root"
$env:ON_DATABASE_TEST_MYSQL_PASSWORD = ""
composer test
```

## Decisões em aberto e roadmap

Veja [DESIGN_DECISIONS.md](DESIGN_DECISIONS.md) para a separação entre decisões de design pendentes e pendências de implementação.

## Licença

MIT. Partes autocontidas de `DatabaseFamily`, `ConnectionInterface`, `PdoConnection`, `ConditionList`, `TagSet`, `StorageType`, `SchemaNaming` e builders de schema foram adaptadas de `guilhermeaiolfi/overnight-data` (licença MIT).
