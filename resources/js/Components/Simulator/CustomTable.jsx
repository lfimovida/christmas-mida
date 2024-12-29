

export default function CustomTable({ columns, rows }) {
    return (
        <section className="text-white p-4 mt-4 w-full uppercase">
            <div className="grid mb-4 grid-cols-3 text-center gap-1 font-bold">
                {columns.map((column, i) => {
                    return (
                        <div key={i} className="bg-lf-orange p-3">{column}</div>
                    )
                })}
            </div>
            {rows.map((row, i) => {
                return (
                    <div key={i} className="grid mb-1 grid-cols-3 text-center gap-1 font-bold text-lf-blue">
                        {row.map((col, ii) => {
                            return (
                                <div key={ii} className="bg-white p-3">{col}</div>
                            )
                        })}
                    </div>
                )
            })}
        </section>
    )
}