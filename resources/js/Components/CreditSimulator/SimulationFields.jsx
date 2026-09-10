import InputError from "@/Components/InputError";

// LF-264 — os cinco inputs da simulação de crédito, partilhados entre a página
// pública (/simular-credito) e a interna (/simulador-credito).
//
// O valor de aquisição é opcional: sem ele não há IMT/Selo de aquisição
// (transferências, construção...), e o simulador diz-lo em vez de inventar.
//
// Os limites (prazo máximo, datas de nascimento aceites) vêm do SERVIDOR, não
// de constantes copiadas: o prazo máximo é o teto do segurador
// (RealVidaHabitacaoSimulator::MAX_TERM_YEARS) e estava aqui em duplicado.
const inputClass =
    "w-full px-4 py-3 rounded-lg bg-white text-neutral-900 border border-neutral-200 focus:outline-none focus:ring-2 focus:ring-accent transition-all";

// Os campos de uma linha alinham-se em três faixas: rótulos, campos, notas.
//
// Sem isto cada campo era uma coluna independente e começava onde o seu próprio
// rótulo acabava — e como "Data de nascimento (1.º proponente)" ocupa duas
// linhas e "Prazo (anos)" ocupa uma, o campo do prazo ficava mais acima do que
// os das datas, na mesma linha.
//
// `subgrid` é o que resolve isto sem inventar alturas: as três faixas são linhas
// da grelha DE FORA, partilhadas por todas as colunas, por isso a altura de cada
// faixa é a do seu conteúdo mais alto e ajusta-se sozinha se um rótulo passar a
// ocupar mais (ou menos) linhas noutra largura de ecrã. Um `min-height` no
// rótulo alinharia hoje e deixaria um buraco à primeira vez que os rótulos
// coubessem todos numa linha.
//
// O espaçamento vertical continua a vir das margens de sempre (mb-2 / mt-1), e
// não do gap da grelha — daí o `sm:gap-y-0`. Abaixo de `sm` cada campo volta a
// ser um bloco normal empilhado, onde não há nada para alinhar.
const fieldRowClass = "grid grid-cols-1 gap-4 sm:gap-6 sm:gap-y-0 sm:grid-rows-3";
const fieldClass = "sm:grid sm:grid-rows-subgrid sm:row-span-3";

export default function SimulationFields({ data, setData, errors = {}, limits = {} }) {
    // M-E — os pisos vêm do servidor (config/credit_simulator.php) como todos
    // os outros limites: este é um motor de crédito à HABITAÇÃO, e abaixo da
    // gama do crédito à habitação nenhum número da página quer dizer nada.
    const { minLoanAmount = 25000, minTermYears = 5, maxTermYears, minBirthDate, maxBirthDate } = limits;

    return (
        <div className="space-y-4 sm:space-y-6">
            <div className={`${fieldRowClass} sm:grid-cols-2`}>
                <div className={fieldClass}>
                    <label htmlFor="loan_amount" className="block text-sm sm:text-base font-medium text-neutral-900 mb-2">
                        Montante do empréstimo (€) *
                    </label>
                    <input
                        type="number"
                        id="loan_amount"
                        min={minLoanAmount}
                        step="0.01"
                        value={data.loan_amount}
                        onChange={(e) => setData("loan_amount", e.target.value)}
                        required
                        className={inputClass}
                        placeholder="Ex: 180000"
                    />
                    <div>
                        <p className="text-xs text-neutral-500 mt-1">
                            Mínimo {Number(minLoanAmount).toLocaleString("pt-PT")} € — este simulador é de crédito à
                            habitação.
                        </p>
                        <InputError message={errors.loan_amount} />
                    </div>
                </div>
                <div className={fieldClass}>
                    <label htmlFor="acquisition_value" className="block text-sm sm:text-base font-medium text-neutral-900 mb-2">
                        Valor de aquisição (€)
                    </label>
                    <input
                        type="number"
                        id="acquisition_value"
                        min="0"
                        step="0.01"
                        value={data.acquisition_value}
                        onChange={(e) => setData("acquisition_value", e.target.value)}
                        className={inputClass}
                        placeholder="Para estimar IMT e Imposto do Selo"
                    />
                    <div>
                        <p className="text-xs text-neutral-500 mt-1">
                            Opcional — usado para estimar o IMT e o Imposto do Selo. Deixe vazio numa transferência de
                            crédito.
                        </p>
                        <InputError message={errors.acquisition_value} />
                    </div>
                </div>
            </div>

            <div className={`${fieldRowClass} sm:grid-cols-3`}>
                <div className={fieldClass}>
                    <label htmlFor="term_years" className="block text-sm sm:text-base font-medium text-neutral-900 mb-2">
                        Prazo (anos) *
                    </label>
                    <input
                        type="number"
                        id="term_years"
                        min={minTermYears}
                        max={maxTermYears}
                        value={data.term_years}
                        onChange={(e) => setData("term_years", e.target.value)}
                        required
                        className={inputClass}
                        placeholder="Ex: 30"
                    />
                    <div>
                        <p className="text-xs text-neutral-500 mt-1">
                            Entre {minTermYears} e {maxTermYears} anos.
                        </p>
                        <InputError message={errors.term_years} />
                    </div>
                </div>
                <div className={fieldClass}>
                    <label htmlFor="birth_date_1" className="block text-sm sm:text-base font-medium text-neutral-900 mb-2">
                        Data de nascimento (1.º proponente) *
                    </label>
                    <input
                        type="date"
                        id="birth_date_1"
                        min={minBirthDate}
                        max={maxBirthDate}
                        value={data.birth_date_1}
                        onChange={(e) => setData("birth_date_1", e.target.value)}
                        required
                        className={inputClass}
                    />
                    {/* Sem nota própria, mas a faixa existe na mesma: é ela que
                        mantém este campo à mesma altura dos vizinhos. */}
                    <div>
                        <InputError message={errors.birth_date_1} />
                    </div>
                </div>
                <div className={fieldClass}>
                    <label htmlFor="birth_date_2" className="block text-sm sm:text-base font-medium text-neutral-900 mb-2">
                        Data de nascimento (2.º proponente)
                    </label>
                    <input
                        type="date"
                        id="birth_date_2"
                        min={minBirthDate}
                        max={maxBirthDate}
                        value={data.birth_date_2}
                        onChange={(e) => setData("birth_date_2", e.target.value)}
                        className={inputClass}
                    />
                    <div>
                        <p className="text-xs text-neutral-500 mt-1">Opcional — só com dois titulares.</p>
                        <InputError message={errors.birth_date_2} />
                    </div>
                </div>
            </div>

            <p className="text-xs text-neutral-500 leading-relaxed">
                As datas de nascimento servem apenas para cotar o seguro de vida no nosso simulador.
            </p>
        </div>
    );
}
