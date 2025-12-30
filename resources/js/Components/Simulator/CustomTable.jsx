

export default function CustomTable({ columns, rows }) {
    return (
        <section className="text-white p-4 mt-4 w-full uppercase">
            {/* Desktop Table Header - Hidden on mobile */}
            <div className="hidden md:grid mb-4 grid-cols-3 text-center gap-1 font-bold">
                {columns.map((column, i) => {
                    return (
                        <div key={i} className="bg-accent p-3">{column}</div>
                    )
                })}
            </div>
            {rows.map((row, i) => {
                return (
                    <div key={i}>
                        {/* Mobile Card Layout */}
                        <div className="md:hidden bg-white rounded-lg p-4 mb-3 text-primary normal-case">
                            {columns.map((column, colIndex) => {
                                return (
                                    <div key={colIndex} className="flex justify-between items-center mb-2 last:mb-0">
                                        <span className="font-bold text-sm">{column}:</span>
                                        <span className="font-semibold">{row[colIndex]}</span>
                                    </div>
                                )
                            })}
                        </div>
                        
                        {/* Desktop Table Row */}
                        <div className="hidden md:grid mb-1 grid-cols-3 text-center gap-1 font-bold text-primary">
                            {row.map((col, ii) => {
                                return (
                                    <div key={ii} className="bg-white p-3">{col}</div>
                                )
                            })}
                        </div>
                    </div>
                )
            })}
        </section>
    )
}