const BASE='/api';

async function request(path,{method='GET',body=null}={}){
  try{
    const response=await fetch(`${BASE}${path}`,{
      method,credentials:'same-origin',headers:body===null?{'Accept':'application/json'}:{'Accept':'application/json','Content-Type':'application/json'},
      ...(body===null?{}:{body:JSON.stringify(body)})
    });
    const data=await response.json().catch(()=>({}));
    return response.ok&&data?.ok!==false?{ok:true,data}:{ok:false,status:response.status,message:data?.message||'ارتباط با سرویس تنظیمات سایت ناموفق بود.',data};
  }catch(error){
    return {ok:false,status:0,message:'سرویس تنظیمات سایت در دسترس نیست.',error};
  }
}

export const fetchPublicSiteSettings=()=>request('/settings/site');
export const fetchAdminSiteSettings=()=>request('/admin/settings/site');
export const saveAdminSiteSettings=(settings)=>request('/admin/settings/site',{method:'PUT',body:{settings}});
export const fetchPublicHomepage=()=>request('/settings/homepage');
export const fetchAdminHomepage=()=>request('/admin/settings/homepage');
export const saveAdminHomepage=(config,expectedVersion,publish=false)=>request('/admin/settings/homepage',{
  method:'PUT',body:{config,expectedVersion,publish}
});
