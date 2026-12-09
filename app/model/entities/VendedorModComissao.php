<?php

use Adianti\Database\TRecord;

/**
 * Comissão por área, modalidade e vendedor (vazio = todas/todos). Lida na venda pela trigger
 * func_trg_mv_jb_sorteio_comissao, na ordem: (área), (área + modalidade), (modalidade),
 * (área + vendedor), (área + modalidade + vendedor) e por fim cad_vendedor.comissao.
 */
class VendedorModComissao extends TRecord
{
    const TABLENAME = 'cfg_vendedor_mod_comissao';
    const PRIMARYKEY = 'vendedor_mod_comissao_id';
    const IDPOLICY = 'serial';

    public function __construct($id = null, $callObjectLoad = TRUE)
    {
        parent::__construct($id, $callObjectLoad);
        parent::addAttribute('area_id');
        parent::addAttribute('modalidade_id');
        parent::addAttribute('vendedor_id');
        parent::addAttribute('comissao');
    }

    public function get_area()
    {
        return Area::find($this->area_id);
    }

    public function get_modalidade()
    {
        return Modalidade::find($this->modalidade_id);
    }

    public function get_vendedor()
    {
        return Vendedor::find($this->vendedor_id);
    }
}
