// Duplo de um layout (AuthenticatedLayout, …) que só passa os filhos: o render
// estático de uma página fica só com o conteúdo dela (LF-1687).
export default function PassThroughLayoutStub({ children }) {
    return <>{children}</>;
}
