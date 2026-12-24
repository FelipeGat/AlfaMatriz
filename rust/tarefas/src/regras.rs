//! Para onde uma tarefa pode ir, e o que cada passagem exige. Espelha `FluxoTarefaService`.

use std::collections::BTreeMap;

use crate::dominio::{Etapa, Tipo};
use Etapa::*;

/// Os passos de quem trabalha na tarefa. Quem faz triagem usa `livres`.
pub fn fluxo(tipo: Tipo, de: Etapa) -> &'static [Etapa] {
    match (tipo.passa_pelos_portoes(), de) {
        (_, Aberta) => &[Backlog, Cancelada],
        (_, Backlog) => &[Aberta, EmAndamento, Cancelada],
        (_, Concluida) => &[EmAndamento],
        (_, Cancelada) => &[Aberta],
        (true, EmAndamento) => &[EmRevisao, Backlog, Cancelada],
        (true, EmRevisao) => &[EmStaging, EmAndamento, Cancelada],
        (true, EmStaging) => &[EmProducao, EmAndamento, Cancelada],
        (true, EmProducao) => &[Concluida, EmStaging, EmAndamento, Cancelada],
        (false, EmAndamento) => &[Concluida, Backlog, Cancelada],
        (false, EmRevisao | EmStaging | EmProducao) => &[EmAndamento, Concluida, Cancelada],
    }
}

/// Quem faz triagem leva para qualquer etapa; a operacional só não tem portões.
pub fn livres(tipo: Tipo, de: Etapa) -> Vec<Etapa> {
    Etapa::TODAS
        .iter()
        .copied()
        .filter(|&e| e != de && (tipo.passa_pelos_portoes() || !e.e_portao()))
        .collect()
}

/// A tabela inteira, para a tela oferecer só o que o servidor aceita.
pub fn tabela() -> BTreeMap<Tipo, BTreeMap<Etapa, &'static [Etapa]>> {
    Tipo::TODAS.iter().map(|&t| (t, Etapa::TODAS.iter().map(|&e| (e, fluxo(t, e))).collect())).collect()
}

/// Voltar um passo na esteira: pede motivo e deixa a marca de devolvida.
pub fn e_retorno(de: Etapa, para: Etapa) -> bool {
    match para {
        EmAndamento => de == Concluida || de.e_portao(),
        EmRevisao => matches!(de, Concluida | EmStaging | EmProducao),
        EmStaging => de == EmProducao,
        _ => false,
    }
}

/// Subir para a revisão leva a entrega: o que foi feito e como testar. Voltar para ela, não.
pub fn pede_entrega(tipo: Tipo, de: Etapa, para: Etapa) -> bool {
    tipo.passa_pelos_portoes() && para == EmRevisao && matches!(de, Aberta | Backlog | EmAndamento | Cancelada)
}

/// Chegar a um portão: é quando se aponta quem examina.
pub fn entra_em_exame(tipo: Tipo, de: Etapa, para: Etapa) -> bool {
    tipo.passa_pelos_portoes() && de != para && para.e_portao()
}

#[cfg(test)]
mod testes {
    use super::*;

    #[test]
    fn o_caminho_do_desenvolvimento_passa_pelos_tres_portoes() {
        for tipo in [Tipo::Desenvolvimento, Tipo::Bug] {
            for passo in [Aberta, Backlog, EmAndamento, EmRevisao, EmStaging, EmProducao, Concluida].windows(2) {
                assert!(fluxo(tipo, passo[0]).contains(&passo[1]), "{passo:?}");
            }
            assert!(!fluxo(tipo, EmAndamento).contains(&Concluida));
        }
    }

    #[test]
    fn a_operacional_conclui_direto_e_nao_tem_portao() {
        assert!(fluxo(Tipo::Operacional, EmAndamento).contains(&Concluida));
        assert!(!livres(Tipo::Operacional, Aberta).iter().any(|e| e.e_portao()));
        assert_eq!(livres(Tipo::Bug, Aberta).len(), 7);
    }

    #[test]
    fn devolver_e_retorno_e_seguir_em_frente_nao() {
        assert!(e_retorno(EmStaging, EmAndamento) && e_retorno(EmProducao, EmStaging) && e_retorno(Concluida, EmAndamento));
        assert!(!e_retorno(Backlog, EmAndamento) && !e_retorno(EmAndamento, EmRevisao) && !e_retorno(EmAndamento, Backlog));
    }

    #[test]
    fn so_quem_sobe_para_a_revisao_leva_entrega() {
        assert!(pede_entrega(Tipo::Bug, EmAndamento, EmRevisao));
        assert!(!pede_entrega(Tipo::Bug, EmStaging, EmRevisao));
        assert!(!pede_entrega(Tipo::Operacional, EmAndamento, EmRevisao));
    }
}
