# ON\Data — registros afetados por comando

Proposta para implementação isolada no ORM. A API PHP abaixo é ilustrativa. O contrato físico de ON\Database já usa `PersistenceCommand`, `WriteIdentity` e `WriteResult`.

```php
$images->afterDelete(function (Outcome $outcome): void {
    foreach ($outcome->records() as $image) {
        // Identidade e status anteriores à remoção, sem lazy loading.
    }
})->returning('status');
```

## Planejamento

1. Registrar em `HookRegistry` a operação lógica, a coleção, o callback e os campos solicitados por essa inscrição. `returning()` configura só esse consumidor. Resolver inscrições antes de congelar cada `Command`, inclusive os comandos filhos de `replace()`. Registrar a origem da operação separadamente. Aplicar a mesma política da coleção protegida a cada exclusão, independente da origem.
2. Solicitar todos os componentes da identidade se houver consumidores de registros, correlação ou reconciliação que dependam dela. Um hook de registros sem campos extras recebe a identidade. Um observador de contagens não exige identidade. Sem demanda, manter a projeção vazia. Reaproveitar chaves individuais já conhecidas quando a correspondência tiver sido confirmada.
3. Unir os campos necessários ao chamador, aos hooks ativos, à política e à reconciliação. Deduplicar por coluna física depois do mapeamento. Resolver permissões por consumidor antes de expandir curingas. Recusar campos proibidos e relações que exigiriam carregamento posterior. Não transformar a união interna em permissão para ler campos de outro consumidor.

## Execução e políticas

- Em `CommandExecutor`, preservar as condições da relação, escopos, versão e identidade codificada na escrita. `withIdentity(new WriteIdentity($primaryColumns, $autoIncrement))` descreve o esquema e **não adiciona WHERE**. Ao substituir `executeDeleteByKey`, mover também a condição de identidade para `$dbConditions`. Preservar `ExpectedAffectedRows` e a negação de acesso para uma correspondência obrigatória ausente.
- Executar `Database::execute($dbCmd)`. Não escolher SQL pelo driver no ORM. Manter os contratos individuais existentes onde há pós-condições específicas. Uma exceção por filtro não repetível, por exemplo um escopo com `EXISTS` no fallback MySQL, deve abortar sem remover o escopo ou tentar uma escrita mais ampla.
- DELETE físico retorna o estado anterior. UPDATE e INSERT retornam o estado após gatilhos imediatos. Exclusão lógica implementada por UPDATE precisa de captura anterior protegida se o contrato exigir estado anterior. Uma leitura comum antes da escrita pode ficar obsoleta. Recusar o plano se a captura não puder ser vinculada às mesmas linhas. Nunca consultar uma linha fisicamente removida para completar um registro.
- A política decide se cada remoção é permitida. Aplicar os guards na escrita. Para uma regra que veta todo o conjunto se **qualquer** imagem estiver protegida, não basta filtrar imagens protegidas e aceitar o restante. Validar o conjunto completo sob bloqueio ou avaliar as pré-imagens dentro da transação antes de publicar ou chamar observadores. Um veto reverte a tentativa inteira, inclusive o restante de `replace()`. Se a regra precisar impedir o próprio disparo de gatilhos, exigir validação anterior sob bloqueio.
- Separar permissão de escrever de permissão de ler. Avaliar acesso de leitura ao DELETE sobre o estado anterior, e ao UPDATE/INSERT sobre o estado final. Capturar os fatos necessários na fase correspondente com a mesma proteção transacional. Quando não for possível comprovar acesso, negar a exposição. Um consumidor obrigatório sem autorização deve falhar antes de receber dados. Não deduzir autorização da chave ou da contagem.

## Resultado e ciclo de vida

`Outcome::records()` fornece uma lista uniforme de zero, um ou muitos registros parciais imutáveis, decodificados pelo storage da coleção, sem anexar ao mapa de identidade. O acesso a campo não projetado falha explicitamente. Correlacionar pela chave completa, nunca pela posição. Usar `matchedRows ?? affectedRows` para conferir a cardinalidade, inclusive em atualizações sem mudança. Manter a projeção combinada privada da tentativa. Entregar a cada handler uma visão restrita, inclusive em `rows` e `firstRow()`, evitando atalhos para dados internos.

Hooks transacionais podem vetar ou agendar escritas na tentativa. Os valores são provisórios. Não atualizar objetos compartilhados, caches, loaders ou filas externas antes do commit externo confirmado. Manter buffers por savepoint, promovê-los ao pai em sucesso e descartá-los em rollback. Reconciliação e observadores externos só após commit. Em resultado indeterminado, suspender a publicação e sinalizar a necessidade de reconciliação. Usar outbox transacional para efeitos externos duráveis.

## Testes de aceitação no ORM

- Exclusão individual, coletiva e por substituição de relação produzem a mesma interface. Veto de uma imagem protegida desfaz todas as alterações. Cobrir zero correspondências e chave composta.
- Dois hooks pedindo campos diferentes compartilham uma projeção SQL. Cada um enxerga apenas seus campos autorizados. Nenhum SELECT posterior ao DELETE. Sem consumidores nem reconciliação pendente, nenhuma projeção.
- UPDATE sem alteração, saída do escopo de leitura e gatilho imediato. Conferir contagens, estado e autorização separadamente.
- Rollback interno capturado pelo pai, veto posterior de outro comando, erro de commit e transação indeterminada não publicam registros cancelados. Repetir nos drivers suportados sem bifurcar o código do ORM.
