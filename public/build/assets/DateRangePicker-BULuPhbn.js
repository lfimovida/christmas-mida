import{r as s,j as r}from"./app-DS2QsrkL.js";import{d as P,p as $}from"./default-CkrwWunM.js";import{a as F}from"./index-CK67bsR2.js";import{f as y}from"./format-CehCyo9r.js";const Y=({onRangeSelect:l,initialStartDate:m,initialEndDate:f})=>{const h=e=>{if(e)try{return $(e,"yyyy-MM-dd",new Date)}catch{return new Date}return new Date},D=()=>{if(m)return h(m);const e=new Date;return new Date(e.getFullYear(),e.getMonth()-1,1)},M=()=>{if(f)return h(f);const e=new Date;return new Date(e.getFullYear(),e.getMonth(),0)},[d,R]=s.useState([{startDate:D(),endDate:M(),key:"selection"}]),[i,x]=s.useState(!1),[t,E]=s.useState({showAbove:!1,alignRight:!1,isMobile:!1,fixedTop:null}),[C,c]=s.useState(!1),n=s.useRef(null),j=s.useRef(null);s.useEffect(()=>{if(i&&n.current){c(!1);const e=()=>{if(!n.current)return;const o=n.current.getBoundingClientRect(),S=window.innerHeight,u=window.innerWidth,a=u<640,W=a?350:400,k=a?Math.min(u-20,320):600,w=S-o.bottom,N=o.top,g=u-o.left,z=o.left,b=w<W&&N>w,L=a?!1:g<k&&z>g;let p=null;if(a&&n.current){const v=n.current.getBoundingClientRect();b?p=Math.max(10,v.top-370):p=v.bottom+8}E({showAbove:b,alignRight:L,isMobile:a,fixedTop:p}),requestAnimationFrame(()=>{c(!0)})};return requestAnimationFrame(()=>{e()}),window.addEventListener("resize",e),window.addEventListener("scroll",e,!0),()=>{window.removeEventListener("resize",e),window.removeEventListener("scroll",e,!0)}}else c(!1)},[i]),s.useEffect(()=>{const e=o=>{n.current&&!n.current.contains(o.target)&&x(!1)};return document.addEventListener("mousedown",e),()=>{document.removeEventListener("mousedown",e)}},[n]);const A=e=>{R([e.selection]),l&&typeof l=="function"&&l(e.selection)};return r.jsxs("div",{className:"relative inline-block w-full sm:w-auto",ref:n,children:[r.jsxs("div",{className:"inline-flex items-center cursor-pointer w-full sm:w-auto rounded-3xl bg-white py-1 px-2 sm:px-3 text-gray-700 text-xs sm:text-sm",style:{boxShadow:"3px 3px 2px #00000059"},onClick:()=>x(!i),children:[r.jsx("div",{className:"text-xs sm:text-sm truncate",children:`${y(d[0].startDate,"dd/MM/yyyy")} - ${y(d[0].endDate,"dd/MM/yyyy")}`}),r.jsx(F,{color:"#00A4DF",className:"ml-1 flex-shrink-0"})]}),i&&r.jsx("div",{ref:j,className:`${t.isMobile?"fixed":"absolute"} z-50 ${!t.isMobile&&(t.showAbove?"bottom-full mb-2":"top-full mt-2")} ${t.isMobile?"left-1/2 -translate-x-1/2":t.alignRight?"right-0":"left-0"} ${C?"opacity-100":"opacity-0 pointer-events-none"}`,style:{...t.isMobile&&t.fixedTop!==null?{top:`${t.fixedTop}px`}:{},maxHeight:"90vh",maxWidth:t.isMobile?"320px":"95vw",width:t.isMobile?"320px":"auto",minWidth:t.isMobile?"280px":"auto",overflowY:"auto",overflowX:"hidden",transition:"opacity 0.1s ease-in-out",boxSizing:"border-box"},children:r.jsxs("div",{className:"bg-white rounded-lg shadow-xl overflow-hidden w-full max-w-full",children:[r.jsx("style",{children:`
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
                        `}),r.jsx(P.DateRange,{editableDateInputs:!0,onChange:A,moveRangeOnFirstSelection:!1,ranges:d})]})})]})};export{Y as D};
