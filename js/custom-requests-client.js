const BASE='/api';

async function request(path,{method='GET',body=null}={}){
  try{
    const response=await fetch(`${BASE}${path}`,{
      method,credentials:'same-origin',headers:body===null?{'Accept':'application/json'}:{'Accept':'application/json','Content-Type':'application/json'},
      ...(body===null?{}:{body:JSON.stringify(body)})
    });
    const data=await response.json().catch(()=>({}));
    return response.ok&&data?.ok!==false?{ok:true,data}:{ok:false,status:response.status,message:data?.message||'ارتباط با سرویس درخواست‌های اختصاصی ناموفق بود.',data};
  }catch(error){
    return {ok:false,status:0,message:'سرویس ثبت درخواست اختصاصی در دسترس نیست.',error};
  }
}

export const submitCustomRequest=(payload)=>request('/custom-requests',{method:'POST',body:payload});
export const fetchAdminCustomRequests=()=>request('/admin/custom-requests?limit=100');
export const updateAdminCustomRequestStatus=(id,status)=>request(`/admin/custom-requests/${encodeURIComponent(id)}`,{method:'PATCH',body:{status}});
export const deleteAdminCustomRequest=(id)=>request(`/admin/custom-requests/${encodeURIComponent(id)}`,{method:'DELETE'});
