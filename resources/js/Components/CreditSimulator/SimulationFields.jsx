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

export default function SimulationFields({ data, setData, errors = {}, limits = {} }) {
    // M-E — os pisos vêm do servidor (config/credit_simulator.php) como todos
    // os outros limites: este é um motor de crédito à HABITAÇÃO, e abaixo da
    // gama do crédito à habitação nenhum número da página quer dizer nada.
    const { minLoanAmount = 25000, minTermYears = 5, maxTermYears, minBirthDate, maxBirthDate } = limits;

    return (
        <div className="space-y-4 sm:space-y-6">
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 sm:gap-6">
                <div>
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
                    <p className="text-xs text-neutral-500 mt-1">
                        Mínimo {Number(minLoanAmount).toLocaleString("pt-PT")} € — este simulador é de crédito à
                        habitação.
                    </p>
                    <InputError message={errors.loan_amount} />
                </div>
                <div>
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
                    <p className="text-xs text-neutral-500 mt-1">
                        Opcional — usado para estimar o IMT e o Imposto do Selo. Deixe vazio numa transferência de crédito.
                    </p>
                    <InputError message={errors.acquisition_value} />
                </div>
            </div>

            <div className="grid grid-cols-1 sm:grid-cols-3 gap-4 sm:gap-6">
                <div>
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
                    <p className="text-xs text-neutral-500 mt-1">
                        Entre {minTermYears} e {maxTermYears} anos.
                    </p>
                    <InputError message={errors.term_years} />
                </div>
                <div>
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
                    <InputError message={errors.birth_date_1} />
                </div>
                <div>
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
                    <p className="text-xs text-neutral-500 mt-1">Opcional — só com dois titulares.</p>
                    <InputError message={errors.birth_date_2} />
                </div>
            </div>

            <p className="text-xs text-neutral-500 leading-relaxed">
                As datas de nascimento servem apenas para cotar o seguro de vida no nosso simulador.
            </p>
        </div>
    );
}
