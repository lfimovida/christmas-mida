<<<<<<< HEAD:public/build/assets/toast-CgAdmHPO.js
import{r as a,t as n,j as i}from"./app-Cd8v3HGO.js";import{c as g,d as p,e as h}from"./index-Co2K-ZQl.js";/**
=======
import{r as a,t as n,j as i}from"./app-CnNhmgku.js";import{c as g,d as p,e as h}from"./index-BmuNidHy.js";/**
>>>>>>> origin/main:public/build/assets/toast-DTsY_GBx.js
 * @license lucide-react v0.488.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const C=t=>t.replace(/([a-z0-9])([A-Z])/g,"$1-$2").toLowerCase(),b=t=>t.replace(/^([A-Z])|[\s-_]+(\w)/g,(e,l,s)=>s?s.toUpperCase():l.toLowerCase()),f=t=>{const e=b(t);return e.charAt(0).toUpperCase()+e.slice(1)},c=(...t)=>t.filter((e,l,s)=>!!e&&e.trim()!==""&&s.indexOf(e)===l).join(" ").trim();/**
 * @license lucide-react v0.488.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */var k={xmlns:"http://www.w3.org/2000/svg",width:24,height:24,viewBox:"0 0 24 24",fill:"none",stroke:"currentColor",strokeWidth:2,strokeLinecap:"round",strokeLinejoin:"round"};/**
 * @license lucide-react v0.488.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const y=a.forwardRef(({color:t="currentColor",size:e=24,strokeWidth:l=2,absoluteStrokeWidth:s,className:r="",children:o,iconNode:u,...d},x)=>a.createElement("svg",{ref:x,...k,width:e,height:e,stroke:t,strokeWidth:s?Number(l)*24/Number(e):l,className:c("lucide",r),...d},[...u.map(([m,w])=>a.createElement(m,w)),...Array.isArray(o)?o:[o]]));/**
 * @license lucide-react v0.488.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const j=(t,e)=>{const l=a.forwardRef(({className:s,...r},o)=>a.createElement(y,{ref:o,iconNode:e,className:c(`lucide-${C(f(t))}`,`lucide-${t}`,s),...r}));return l.displayName=f(t),l};/**
 * @license lucide-react v0.488.0 - ISC
 *
 * This source code is licensed under the ISC license.
 * See the LICENSE file in the root directory of this source tree.
 */const A=[["circle",{cx:"12",cy:"12",r:"10",key:"1mglay"}],["path",{d:"M12 16v-4",key:"1dtifu"}],["path",{d:"M12 8h.01",key:"e9boi3"}]],v=j("info",A);function P({message:t,type:e,description:l,position:s,iconNew:r}){if(e==="success")return n.success(t,{description:l,position:s||"bottom-left",unstyled:!0,style:{backgroundColor:"#fff"},classNames:{toast:"w-full max-w-[320px] grid grid-cols-toast items-center gap-3 p-6 rounded-md",description:"text-slate-500 w-full text-left text-xs ",title:"text-slate-600 w-full text-left text-sm ",content:"w-full min-w-full "},icon:r||i.jsx(g,{className:"text-center text-emerald-500 rounded-full ",size:30,weight:"fill"})});if(e==="error")return n.error(t,{position:s||"bottom-left",description:l,unstyled:!0,style:{backgroundColor:"#fff"},classNames:{toast:"w-full max-w-[320px] grid grid-cols-toast items-center gap-3 p-6 rounded-md",description:"text-slate-500 w-full text-left text-xs ",title:"text-slate-600 w-full text-left text-sm ",content:"w-full min-w-full "},icon:r||i.jsx(p,{className:" text-red-500 rounded-full",size:30,weight:"fill"})});if(e==="info")return n.info(t,{position:s||"bottom-left",description:l,unstyled:!0,style:{backgroundColor:"#fff"},classNames:{toast:"w-full max-w-[320px] grid grid-cols-toast items-center gap-3 p-6 rounded-md",description:"text-slate-500 w-full text-left text-xs ",title:"text-slate-600 w-full text-left text-sm ",content:"w-full min-w-full "},icon:r||i.jsx(v,{size:30,weight:"fill",className:"text-dc-600"})});if(e==="warning")return n.warning(t,{position:s||"bottom-left",description:l,unstyled:!0,style:{backgroundColor:"#fff"},classNames:{toast:"w-full max-w-[320px] grid grid-cols-toast items-center gap-3 p-6 rounded-md",description:"text-slate-500 w-full text-left text-xs ",title:"text-slate-600 w-full text-left text-sm ",content:"w-full min-w-full "},icon:r||i.jsx(h,{className:"text-slate-600",size:30,weight:"fill"})})}export{j as c,P as h};
