import { cn } from '@/lib/utils';

// Anúncios ativos lidos no Mercado Livre (não na Adman), pelo polos:anuncios-ativos das 08:40
// com a conta conectada da empresa (TKT-0048). Leitura velha aparece apagada, com a data.
export function AnunciosAtivosMl({ leitura, className }) {
    if (!leitura) {
        return (
            <span className={cn('text-white/30', className)} title="O Mercado Livre ainda não informou: a leitura é feita com a conta autorizada pela própria empresa.">
                —
            </span>
        );
    }
    return (
        <span
            className={cn('tabular-nums', leitura.fresco ? 'text-white/80' : 'text-white/35', className)}
            title={`Lido no Mercado Livre em ${leitura.lido_em ?? '—'}${leitura.fresco ? '' : ' (leitura antiga)'}`}
        >
            {leitura.ativos.toLocaleString('pt-BR')}
        </span>
    );
}

