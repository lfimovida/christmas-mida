import{r as o,j as s}from"./app-BCAfovbg.js";import{d as L,p as S}from"./default-BmrzyYZi.js";import{a as Y}from"./index-Bp3ovsuA.js";import{f as C}from"./format-D3EPARPu.js";const H=(i,r)=>i instanceof Date&&r instanceof Date&&i.getFullYear()<=2e3&&r.getFullYear()>=2100,O=({onRangeSelect:i,initialStartDate:r,initialEndDate:c,overrideLabel:x})=>{const h=e=>{if(e)try{return S(e,"yyyy-MM-dd",new Date)}catch{return new Date}return new Date},w=()=>{if(r)return h(r);const e=new Date;return new Date(e.getFullYear(),e.getMonth(),1)},g=()=>{if(c)return h(c);const e=new Date;return new Date(e.getFullYear(),e.getMonth()+1,0)},[l,y]=o.useState([{startDate:w(),endDate:g(),key:"selection"}]);o.useEffect(()=>{y([{startDate:w(),endDate:g(),key:"selection"}])},[r,c]);const[u,D]=o.useState(!1),[t,j]=o.useState({showAbove:!1,alignRight:!1,isMobile:!1,fixedTop:null}),[k,p]=o.useState(!1),n=o.useRef(null),W=o.useRef(null);o.useEffect(()=>{if(u&&n.current){p(!1);const e=()=>{if(!n.current)return;const a=n.current.getBoundingClientRect(),E=window.innerHeight,m=window.innerWidth,d=m<640,N=d?350:400,z=d?Math.min(m-20,320):600,b=E-a.bottom,F=a.top,v=m-a.left,P=a.left,M=b<N&&F>b,$=d?!1:v<z&&P>v;let f=null;if(d&&n.current){const R=n.current.getBoundingClientRect();M?f=Math.max(10,R.top-370):f=R.bottom+8}j({showAbove:M,alignRight:$,isMobile:d,fixedTop:f}),requestAnimationFrame(()=>{p(!0)})};return requestAnimationFrame(()=>{e()}),window.addEventListener("resize",e),window.addEventListener("scroll",e,!0),()=>{window.removeEventListener("resize",e),window.removeEventListener("scroll",e,!0)}}else p(!1)},[u]),o.useEffect(()=>{const e=a=>{n.current&&!n.current.contains(a.target)&&D(!1)};return document.addEventListener("mousedown",e),()=>{document.removeEventListener("mousedown",e)}},[n]);const A=e=>{y([e.selection]),i&&typeof i=="function"&&i(e.selection)};return s.jsxs("div",{className:"relative inline-block w-full sm:w-auto",ref:n,children:[s.jsxs("div",{className:"inline-flex items-center cursor-pointer w-full sm:w-auto rounded-3xl bg-white py-1 px-2 sm:px-3 text-gray-700 text-xs sm:text-sm",style:{boxShadow:"3px 3px 2px #00000059"},onClick:()=>D(!u),children:[s.jsx("div",{className:"text-xs sm:text-sm truncate",children:x&&!r&&!c?x:H(l[0].startDate,l[0].endDate)?"Desde sempre":`${C(l[0].startDate,"dd/MM/yyyy")} - ${C(l[0].endDate,"dd/MM/yyyy")}`}),s.jsx(Y,{color:"#333333",className:"ml-1 flex-shrink-0"})]}),u&&s.jsx("div",{ref:W,className:`${t.isMobile?"fixed":"absolute"} z-50 ${!t.isMobile&&(t.showAbove?"bottom-full mb-2":"top-full mt-2")} ${t.isMobile?"left-1/2 -translate-x-1/2":t.alignRight?"right-0":"left-0"} ${k?"opacity-100":"opacity-0 pointer-events-none"}`,style:{...t.isMobile&&t.fixedTop!==null?{top:`${t.fixedTop}px`}:{},maxHeight:"90vh",maxWidth:t.isMobile?"320px":"95vw",width:t.isMobile?"320px":"auto",minWidth:t.isMobile?"280px":"auto",overflowY:"auto",overflowX:"hidden",transition:"opacity 0.1s ease-in-out",boxSizing:"border-box"},children:s.jsxs("div",{className:"bg-white rounded-lg shadow-xl overflow-hidden w-full max-w-full",children:[s.jsx("style",{children:`
                            @media (max-width: 640px) {
                                .rdrCalendarWrapper,
                                .rdrDateRangeWrapper,
                                .rdrDateRangePickerWrapper,
                                .rdrMonth {
                                    width: 100% !important;
                                    max-width: 320px !important;
                                }
                                .rdrWeekDays,
                                .rdrDays {
                                    padding: 0 2px !important;
                                }
                                .rdrWeekDay {
                                    font-size: 10px !important;
                                    padding: 3px 0 !important;
                                }
                                .rdrDay {
                                    min-width: 24px !important;
                                    width: 24px !important;
                                    height: 24px !important;
                                    font-size: 10px !important;
                                    margin: 2px !important;
                                }
                                .rdrDayNumber,
                                .rdrDayNumber span {
                                    font-size: 10px !important;
                                }
                            }
                        `}),s.jsx(L.DateRange,{editableDateInputs:!0,onChange:A,moveRangeOnFirstSelection:!1,ranges:l})]})})]})};export{O as D};
