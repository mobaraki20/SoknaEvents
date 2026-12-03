'use strict';
// Candidate, no network fetch, no current brand lookup, no storage.
window.SoknaVisualSnapshot=(()=>{
 const colors=Object.freeze({teal:'#0f6b66',navy:'#24527a',plum:'#80456e',charcoal:'#45505e'});
 const name=v=>typeof v==='string'&&v.trim()!==''&&v.length<=1024&&!/[\x00-\x1f\x7f]/.test(v);
 function validate(v,expected){return !!(v&&Object.keys(v).sort().join(',')==='display_name,logo_jpeg,palette,product_name,revision'&&Number.isSafeInteger(v.revision)&&v.revision>0&&name(v.display_name)&&name(v.product_name)&&(expected===undefined||v.display_name===expected)&&Object.hasOwn(colors,v.palette)&&(v.logo_jpeg===null||typeof v.logo_jpeg==='string'&&v.logo_jpeg.length<=1398104&&v.logo_jpeg.length>0&&v.logo_jpeg.length%4===0&&/^[A-Za-z0-9+/]+={0,2}$/.test(v.logo_jpeg)));}
 async function logo(v){if(!validate(v))throw Error('visual');if(v.logo_jpeg===null)return null;const img=new Image();img.src='data:image/jpeg;base64,'+v.logo_jpeg;await img.decode();if(img.naturalWidth<1||img.naturalHeight<1||img.naturalWidth>1600||img.naturalHeight>1600)throw Error('logo');return img;}
 return Object.freeze({colors,validate,logo});
})();
