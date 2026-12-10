import { useState } from 'react';
import { router } from '@inertiajs/react';
import { X } from 'lucide-react';

// "+ Novo Onboarding": cria a empresa de Polos (ou vincula a uma já cadastrada) e a ficha
// de onboarding. Usado no Painel Polos (TKT-0047) e na tela de Onboarding. O controller
// devolve `back()`, então a tela de onde o botão foi clicado recarrega com a empresa nova.
//
// preserveState: sem ele o Inertia remonta a tela na volta — inclusive quando a resposta é
// erro —, então o aviso "empresa já cadastrada, deseja vincular?" sumia junto com o modal, e
// a tela voltava para a lente Geral, onde o filtro Só M1–M4 escondia a empresa nova (M0).
// `onCriada` (opcional) roda depois de criar: o Painel abre a lente Onboarding.
export default function NovaImplModal({ onClose, onCriada }) {
    const [nome, setNome] = useState('');
    const [saving, setSaving] = useState(false);
    const [aviso, setAviso] = useState(null); // mensagem de confirmação quando empresa já existe
    const [erro, setErro] = useState(null);   // ex.: a empresa já tem onboarding

    function submit(e) {
        e.preventDefault();
        if (!nome.trim()) return;
        setSaving(true);
        setErro(null);
        router.post(route('mlb.implementacao.criar'), { nome }, {
            onError: (errors) => {
                setSaving(false);
                if (errors.empresa_existente) setAviso(errors.empresa_existente);
                else setErro(errors.nome ?? Object.values(errors ?? {})[0] ?? 'Não foi possível criar.');
            },
            onSuccess: () => { setSaving(false); onClose(); onCriada?.(); },
            preserveScroll: true,
            preserveState: true,
        });
    }

    function confirmar() {
        setSaving(true);
        router.post(route('mlb.implementacao.criar'), { nome, confirmar: true }, {
            onSuccess: () => onCriada?.(),
            onFinish: () => { setSaving(false); onClose(); },
            preserveScroll: true,
            preserveState: true,
        });
    }

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/70 backdrop-blur-sm">
            <div className="card-ecf rounded-2xl w-full max-w-sm p-6">
                <div className="flex items-center justify-between mb-5">
                    <div>
                        <h2 className="text-white font-bold text-base">Novo Onboarding</h2>
                        <p className="text-white/40 text-[12px] mt-0.5">
                            {aviso ? 'Empresa já cadastrada' : 'Empresa Polos · será criada automaticamente'}
                        </p>
                    </div>
                    <button onClick={onClose} className="p-1.5 text-white/30 hover:text-white/70 transition-colors">
                        <X size={16} />
                    </button>
                </div>

                {aviso ? (
                    <div className="space-y-4">
                        <p className="text-amber-300 text-[13px] leading-relaxed bg-amber-500/10 border border-amber-500/20 rounded-lg px-3 py-2.5">
                            {aviso}
                        </p>
                        <div className="flex justify-end gap-2">
                            <button type="button" onClick={() => setAviso(null)} className="px-4 py-2 text-[13px] text-white/50 hover:text-white transition-colors">
                                Voltar
                            </button>
                            <button
                                onClick={confirmar}
                                disabled={saving}
                                className="px-4 py-2 rounded-lg bg-ecf-yellow text-[#252525] font-semibold text-[13px] hover:brightness-110 transition-all disabled:opacity-50"
                            >
                                {saving ? 'Vinculando...' : 'Sim, vincular'}
                            </button>
                        </div>
                    </div>
                ) : (
                    <form onSubmit={submit} className="space-y-4">
                        <div>
                            <label className="text-white/50 text-[11px] font-medium uppercase tracking-wider block mb-1.5">Nome da Empresa</label>
                            <input
                                type="text"
                                value={nome}
                                onChange={e => setNome(e.target.value)}
                                placeholder="Ex: Casa A"
                                autoFocus
                                className="w-full h-10 px-3 rounded-lg border border-white/[0.08] bg-white/[0.03] text-white text-[13px] focus:outline-none focus:border-ecf-yellow/40 placeholder:text-white/20"
                            />
                            {erro && <p className="mt-1.5 text-red-300 text-[12px] leading-snug">{erro}</p>}
                        </div>
                        <div className="flex justify-end gap-2 pt-1">
                            <button type="button" onClick={onClose} className="px-4 py-2 text-[13px] text-white/50 hover:text-white transition-colors">
                                Cancelar
                            </button>
                            <button
                                type="submit"
                                disabled={saving || !nome.trim()}
                                className="px-4 py-2 rounded-lg bg-ecf-yellow text-[#252525] font-semibold text-[13px] hover:brightness-110 transition-all disabled:opacity-50"
                            >
                                {saving ? 'Verificando...' : 'Criar e Gerar Link'}
                            </button>
                        </div>
                    </form>
                )}
            </div>
        </div>
    );
}
