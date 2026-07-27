import{r as o,j as s}from"./app-CUwsj887.js";import{d as S,p as $}from"./default-DT6LX_7B.js";import{a as F}from"./index-DSaQEijL.js";import{f as R}from"./format-D3EPARPu.js";const Y=({onRangeSelect:l,initialStartDate:d,initialEndDate:c})=>{const x=e=>{if(e)try{return $(e,"yyyy-MM-dd",new Date)}catch{return new Date}return new Date},h=()=>{if(d)return x(d);const e=new Date;return new Date(e.getFullYear(),e.getMonth(),1)},w=()=>{if(c)return x(c);const e=new Date;return new Date(e.getFullYear(),e.getMonth()+1,0)},[u,g]=o.useState([{startDate:h(),endDate:w(),key:"selection"}]);o.useEffect(()=>{g([{startDate:h(),endDate:w(),key:"selection"}])},[d,c]);const[a,y]=o.useState(!1),[t,C]=o.useState({showAbove:!1,alignRight:!1,isMobile:!1,fixedTop:null}),[j,p]=o.useState(!1),n=o.useRef(null),k=o.useRef(null);o.useEffect(()=>{if(a&&n.current){p(!1);const e=()=>{if(!n.current)return;const r=n.current.getBoundingClientRect(),E=window.innerHeight,m=window.innerWidth,i=m<640,W=i?350:400,N=i?Math.min(m-20,320):600,b=E-r.bottom,z=r.top,v=m-r.left,L=r.left,D=b<W&&z>b,P=i?!1:v<N&&L>v;let f=null;if(i&&n.current){const M=n.current.getBoundingClientRect();D?f=Math.max(10,M.top-370):f=M.bottom+8}C({showAbove:D,alignRight:P,isMobile:i,fixedTop:f}),requestAnimationFrame(()=>{p(!0)})};return requestAnimationFrame(()=>{e()}),window.addEventListener("resize",e),window.addEventListener("scroll",e,!0),()=>{window.removeEventListener("resize",e),window.removeEventListener("scroll",e,!0)}}else p(!1)},[a]),o.useEffect(()=>{const e=r=>{n.current&&!n.current.contains(r.target)&&y(!1)};return document.addEventListener("mousedown",e),()=>{document.removeEventListener("mousedown",e)}},[n]);const A=e=>{g([e.selection]),l&&typeof l=="function"&&l(e.selection)};return s.jsxs("div",{className:"relative inline-block w-full sm:w-auto",ref:n,children:[s.jsxs("div",{className:"inline-flex items-center cursor-pointer w-full sm:w-auto rounded-3xl bg-white py-1 px-2 sm:px-3 text-gray-700 text-xs sm:text-sm",style:{boxShadow:"3px 3px 2px #00000059"},onClick:()=>y(!a),children:[s.jsx("div",{className:"text-xs sm:text-sm truncate",children:`${R(u[0].startDate,"dd/MM/yyyy")} - ${R(u[0].endDate,"dd/MM/yyyy")}`}),s.jsx(F,{color:"#00A4DF",className:"ml-1 flex-shrink-0"})]}),a&&s.jsx("div",{ref:k,className:`${t.isMobile?"fixed":"absolute"} z-50 ${!t.isMobile&&(t.showAbove?"bottom-full mb-2":"top-full mt-2")} ${t.isMobile?"left-1/2 -translate-x-1/2":t.alignRight?"right-0":"left-0"} ${j?"opacity-100":"opacity-0 pointer-events-none"}`,style:{...t.isMobile&&t.fixedTop!==null?{top:`${t.fixedTop}px`}:{},maxHeight:"90vh",maxWidth:t.isMobile?"320px":"95vw",width:t.isMobile?"320px":"auto",minWidth:t.isMobile?"280px":"auto",overflowY:"auto",overflowX:"hidden",transition:"opacity 0.1s ease-in-out",boxSizing:"border-box"},children:s.jsxs("div",{className:"bg-white rounded-lg shadow-xl overflow-hidden w-full max-w-full",children:[s.jsx("style",{children:`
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
                        `}),s.jsx(S.DateRange,{editableDateInputs:!0,onChange:A,moveRangeOnFirstSelection:!1,ranges:u})]})})]})};export{Y as D};
