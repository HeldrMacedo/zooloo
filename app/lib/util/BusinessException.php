<?php

/**
 * Regra de negócio violada: a mensagem é para o usuário final.
 *
 * O roteador REST (`rest.php`) devolve a mensagem desta exceção mesmo com `debug = 0`
 * (HTTP 422), ao contrário de `Exception` genérica, que vira "Erro interno".
 * Use só com mensagens seguras para exibir (nada de SQL, caminho ou dado de outro vendedor).
 */
class BusinessException extends Exception
{
}
