// LF-1553 — página de fixture do guidedTourEngine.test.mjs: o GuidedTourRunner
// real (o mesmo que o GuidedTourMount liga ao Inertia), com âncoras de mentira
// e as gravações apanhadas em window.__records. O teste monta-o com
// window.__mount({ guidedTours, component, search, anchors }).
import { createRoot } from 'react-dom/client';
import GuidedTourRunner from '@/Components/GuidedTour/GuidedTourRunner';

window.__records = [];

function Page({ guidedTours, component, search, anchors, userId = 7, failRecord = false }) {
    return (
        <div>
            <a href="#antes" id="antes">Antes</a>
            <div style={{ height: 300 }} />
            {anchors.map((a) => (
                <div key={a} data-tour={a} style={{ margin: 40, padding: 20, width: 220 }}>
                    Área {a}
                </div>
            ))}
            {/* Uma âncora que existe mas está escondida (o ramo do telemóvel no desktop). */}
            <div data-tour="escondida" style={{ display: 'none' }}>escondida</div>
            <div style={{ height: 900 }} />
            <a href="#depois" id="depois">Depois</a>
            <GuidedTourRunner
                guidedTours={guidedTours}
                component={component}
                search={search}
                userId={userId}
                record={(key, status) => {
                    window.__records.push({ key, status });
                    // Como o 403 do servidor: o GuidedTourMount engole o erro.
                    if (failRecord) return Promise.reject(new Error('403')).catch(() => {});
                    return Promise.resolve();
                }}
            />
        </div>
    );
}

window.__mount = (props) => {
    createRoot(document.getElementById('app')).render(<Page {...props} />);
};
