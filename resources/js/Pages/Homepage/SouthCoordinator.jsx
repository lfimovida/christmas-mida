import NorthCoordinatorHomepage from "./NorthCoordinator";

// LF-100326 — Coordenador(a) Sul: a mesma página do Coordenador(a) Norte.
export default function SouthCoordinatorHomepage({ auth }) {
    return <NorthCoordinatorHomepage auth={auth} />;
}
