import{r as s,j as r}from"./app-Dk480D-U.js";import{d as P,p as $}from"./default-ComvIWGA.js";import{a as F}from"./index-DV4Sd6-f.js";import{f as b}from"./format-CehCyo9r.js";const q=({onRangeSelect:l,initialStartDate:m,initialEndDate:f})=>{const x=e=>{if(e)try{return $(e,"yyyy-MM-dd",new Date)}catch{return new Date}return new Date},v=()=>{if(m)return x(m);const e=new Date,n=new Date(e);return n.setDate(e.getDate()-30),n},M=()=>f?x(f):new Date,[d,R]=s.useState([{startDate:v(),endDate:M(),key:"selection"}]),[a,w]=s.useState(!1),[t,C]=s.useState({showAbove:!1,alignRight:!1,isMobile:!1,fixedTop:null}),[j,c]=s.useState(!1),o=s.useRef(null),A=s.useRef(null);s.useEffect(()=>{if(a&&o.current){c(!1);const e=()=>{if(!o.current)return;const n=o.current.getBoundingClientRect(),W=window.innerHeight,p=window.innerWidth,i=p<640,k=i?350:400,S=i?Math.min(p-20,320):600,h=W-n.bottom,N=n.top,g=p-n.left,z=n.left,y=h<k&&N>h,L=i?!1:g<S&&z>g;let u=null;if(i&&o.current){const D=o.current.getBoundingClientRect();y?u=Math.max(10,D.top-370):u=D.bottom+8}C({showAbove:y,alignRight:L,isMobile:i,fixedTop:u}),requestAnimationFrame(()=>{c(!0)})};return requestAnimationFrame(()=>{e()}),window.addEventListener("resize",e),window.addEventListener("scroll",e,!0),()=>{window.removeEventListener("resize",e),window.removeEventListener("scroll",e,!0)}}else c(!1)},[a]),s.useEffect(()=>{const e=n=>{o.current&&!o.current.contains(n.target)&&w(!1)};return document.addEventListener("mousedown",e),()=>{document.removeEventListener("mousedown",e)}},[o]);const E=e=>{R([e.selection]),l&&typeof l=="function"&&l(e.selection)};return r.jsxs("div",{className:"relative inline-block w-full sm:w-auto",ref:o,children:[r.jsxs("div",{className:"inline-flex items-center cursor-pointer w-full sm:w-auto rounded-3xl bg-white py-1 px-2 sm:px-3 text-gray-700 text-xs sm:text-sm",style:{boxShadow:"3px 3px 2px #00000059"},onClick:()=>w(!a),children:[r.jsx("div",{className:"text-xs sm:text-sm truncate",children:`${b(d[0].startDate,"dd/MM/yyyy")} - ${b(d[0].endDate,"dd/MM/yyyy")}`}),r.jsx(F,{color:"#00A4DF",className:"ml-1 flex-shrink-0"})]}),a&&r.jsx("div",{ref:A,className:`${t.isMobile?"fixed":"absolute"} z-50 ${!t.isMobile&&(t.showAbove?"bottom-full mb-2":"top-full mt-2")} ${t.isMobile?"left-1/2 -translate-x-1/2":t.alignRight?"right-0":"left-0"} ${j?"opacity-100":"opacity-0 pointer-events-none"}`,style:{...t.isMobile&&t.fixedTop!==null?{top:`${t.fixedTop}px`}:{},maxHeight:"90vh",maxWidth:t.isMobile?"320px":"95vw",width:t.isMobile?"320px":"auto",minWidth:t.isMobile?"280px":"auto",overflowY:"auto",overflowX:"hidden",transition:"opacity 0.1s ease-in-out",boxSizing:"border-box"},children:r.jsxs("div",{className:"bg-white rounded-lg shadow-xl overflow-hidden w-full max-w-full",children:[r.jsx("style",{children:`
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
                        `}),r.jsx(P.DateRange,{editableDateInputs:!0,onChange:E,moveRangeOnFirstSelection:!1,ranges:d})]})})]})};export{q as D};
