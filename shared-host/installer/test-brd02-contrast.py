#!/usr/bin/env python3
"""Installed-product BRD02 acceptance: sidebar keyboard focus and notice contrast.
Disposable CI installation only. No settings are persisted and no provider is called.
"""
import hashlib
import json
import os
import re
from pathlib import Path
from playwright.sync_api import sync_playwright, expect

temp=Path(os.environ["RUNNER_TEMP"])
out=temp/"brd02-contrast"
out.mkdir(exist_ok=True)
prefix="/delivery-clean-test"
origin="https://localhost:8443"
root=origin+prefix
cfg=json.loads((temp/"install-browser.json").read_text())[prefix]["form"]
pkg=temp/"delivery-package/SOKNA-EVENTS-SHARED-HOST-FIRST-USE-QA.zip"
palettes=("teal","navy","plum","charcoal")
themes=("light","dark")
measurements=[]
notices=[]
outputs=[]
errors=[]
api_post_calls=[]
api_write_requests=[]
read_only_post_paths={"/api/manage/list","/api/manage/pending"}
status="FAIL"

def check(name,value):
    if not value:
        raise AssertionError(name)
    print("PASS",name,flush=True)

def rgb_values(value):
    found=re.findall(r"rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)",value)
    return [tuple(int(c) for c in row) for row in found]

def channel(v):
    v=v/255
    return v/12.92 if v<=0.04045 else ((v+0.055)/1.055)**2.4

def luminance(rgb):
    r,g,b=(channel(v) for v in rgb)
    return .2126*r+.7152*g+.0722*b

def contrast(a,b):
    hi,lo=sorted((luminance(a),luminance(b)),reverse=True)
    return (hi+.05)/(lo+.05)

def write_receipt():
    receipt={
        "format":1,
        "scope":"BRD02 installed sidebar keyboard focus and notice contrast",
        "source_commit":os.environ["GITHUB_SHA"],
        "run_id":os.environ["GITHUB_RUN_ID"],
        "run_attempt":os.environ["GITHUB_RUN_ATTEMPT"],
        "zip_sha256":hashlib.sha256(pkg.read_bytes()).hexdigest() if pkg.is_file() else None,
        "installation":"disposable Apache HTTPS delivery-clean installation",
        "palette_mode":"isolated DOM state only; no brand settings persisted",
        "theme_mode":"isolated DOM state only; no theme preference persisted",
        "provider_calls":"none",
        "production_authorized":False,
        "status":status,
        "measurements":measurements,
        "notices":notices,
        "outputs":outputs,
        "api_read_only_post_calls":api_post_calls,
        "api_write_requests":api_write_requests,
        "errors":errors,
    }
    (out/"brd02-receipt.json").write_text(json.dumps(receipt,ensure_ascii=False,indent=2))

def focus_measure(page,link,viewport,palette,theme,state,hover=False):
    page.mouse.move(1,1)
    page.keyboard.press("Tab")
    link.evaluate("(el)=>el.focus({preventScroll:true})")
    if hover:
        box=link.bounding_box()
        if not box:
            raise AssertionError("sidebar link has no visible geometry")
        page.mouse.move(box["x"]+box["width"]/2,box["y"]+box["height"]/2)
    expect(link).to_be_focused()
    data=link.evaluate("""el=>{
      const s=getComputedStyle(el),side=getComputedStyle(el.closest('.product-sidebar'));
      return {
        focus_visible:el.matches(':focus-visible'),
        hover:el.matches(':hover'),
        active:el.getAttribute('aria-current')==='page',
        outline_color:s.outlineColor,
        outline_style:s.outlineStyle,
        outline_width:s.outlineWidth,
        outline_offset:s.outlineOffset,
        sidebar_background:side.backgroundImage
      };
    }""")
    ring=rgb_values(data["outline_color"])
    stops=rgb_values(data["sidebar_background"])
    if len(ring)!=1 or len(stops)<2:
        raise AssertionError("computed focus or sidebar gradient colors unavailable")
    ratio=min(contrast(ring[0],stop) for stop in stops)
    check(f"{viewport}/{palette}/{theme}/{state}: keyboard focus-visible",data["focus_visible"] is True)
    check(f"{viewport}/{palette}/{theme}/{state}: 2px solid outline",data["outline_style"]=="solid" and data["outline_width"]=="2px")
    check(f"{viewport}/{palette}/{theme}/{state}: 2px offset",data["outline_offset"]=="2px")
    check(f"{viewport}/{palette}/{theme}/{state}: focus ring contrast >= 3:1",ratio>=3.0)
    if state=="hover":
        check(f"{viewport}/{palette}/{theme}/{state}: actual hover state",data["hover"] is True)
    if state=="active":
        check(f"{viewport}/{palette}/{theme}/{state}: actual active route",data["active"] is True)
    measurements.append({
        "viewport":viewport,"palette":palette,"theme":theme,"state":state,
        "focus_visible":data["focus_visible"],"hover":data["hover"],"active":data["active"],
        "outline_color":data["outline_color"],"outline_style":data["outline_style"],
        "outline_width":data["outline_width"],"outline_offset":data["outline_offset"],
        "sidebar_background":data["sidebar_background"],"minimum_contrast":round(ratio,4),
        "contrast_threshold":3.0
    })

try:
    with sync_playwright() as p:
        browser=p.chromium.launch(headless=True)
        ctx=browser.new_context(ignore_https_errors=True,viewport={"width":1440,"height":1000},color_scheme="light")
        s=ctx.request.get(root+"/api/session")
        assert s.ok,(s.status,s.text()[:120])
        session=s.json()
        login=ctx.request.post(root+"/api/login",data={"username":cfg["admin_user"],"password":cfg["admin_password"]},headers={"Origin":origin,"X-CSRF-Token":session["csrf"],"Content-Type":"application/json"})
        assert login.ok,(login.status,login.text()[:120])
        page=ctx.new_page()
        page.set_default_timeout(15000)
        page_errors=[]
        page.on("pageerror",lambda e:page_errors.append(str(e)))
        def track_api_request(req):
            if not req.url.startswith(root+"/api/") or req.method in ("GET","HEAD","OPTIONS"):
                return
            path=req.url.split("?")[0].removeprefix(root)
            call={"method":req.method,"path":path}
            api_post_calls.append(call)
            if not (req.method=="POST" and path in read_only_post_paths):
                api_write_requests.append(call)
        page.on("request",track_api_request)
        page.goto(root+"/events.html?manage=1",wait_until="domcontentloaded")
        expect(page.locator("body")).to_have_class(re.compile(r"\bproduct-auth\b"))
        page.wait_for_function("""()=>window.SoknaBrand&&['teal','navy','plum','charcoal'].includes(document.documentElement.dataset.brandPalette)""")
        page.wait_for_function("""()=>document.querySelectorAll('.product-sidebar .product-nav-link:not([hidden])').length>=5""")
        expect(page.locator(".product-sidebar")).to_be_visible()
        active=page.locator(".product-sidebar .product-nav-link[aria-current='page']:not([hidden])").first
        normal=page.locator(".product-sidebar .product-nav-link:not([aria-current='page']):not([hidden])").first
        expect(active).to_be_visible()
        expect(normal).to_be_visible()

        page.evaluate("""()=>{
          const old=document.getElementById('brd02-notice-probe');if(old)old.remove();
          const holder=document.createElement('section');
          holder.id='brd02-notice-probe';
          holder.style.cssText='position:fixed;right:16px;top:88px;z-index:15;width:min(360px,calc(100vw - 32px));display:grid;gap:8px;pointer-events:none';
          for(const [kind,cls] of [['info','notice'],['success','notice success'],['warning','notice warning'],['danger','notice danger'],['error','notice error']]){
            const el=document.createElement('div');el.className=cls;el.dataset.noticeKind=kind;
            el.textContent='پیام نمونه برای بررسی کنتراست';
            holder.append(el);
          }
          document.body.append(holder);
        }""")

        for viewport,width,height in (("desktop",1440,1000),("mobile",390,844)):
            page.set_viewport_size({"width":width,"height":height})
            if viewport=="mobile":
                check("mobile breakpoint active",page.evaluate("()=>matchMedia('(max-width: 1023px)').matches"))
                toggle=page.locator(".shell-toggle")
                expect(toggle).to_be_visible()
                expect(toggle).to_have_attribute("aria-expanded","false")
                toggle.click()
                page.wait_for_function("""()=>document.body.classList.contains('product-menu-open')&&document.querySelector('.product-sidebar')?.getAttribute('role')==='dialog'""")
                expect(page.locator(".product-sidebar")).to_be_visible()
                expect(page.locator(".product-sidebar")).to_have_attribute("aria-modal","true")
                expect(toggle).to_have_attribute("aria-expanded","true")

            for theme in themes:
                for palette in palettes:
                    page.evaluate("""v=>{
                      document.documentElement.dataset.theme=v.theme;
                      document.documentElement.dataset.brandPalette=v.palette;
                      getComputedStyle(document.documentElement).getPropertyValue('--sc-highlight');
                    }""",{"theme":theme,"palette":palette})
                    page.wait_for_function("() => document.documentElement.dataset.theme === "+json.dumps(theme)+" && document.documentElement.dataset.brandPalette === "+json.dumps(palette))

                    notice_data=page.evaluate("""()=>[...document.querySelectorAll('#brd02-notice-probe [data-notice-kind]')].map(el=>{
                      const s=getComputedStyle(el);return {kind:el.dataset.noticeKind,color:s.color,background:s.backgroundColor,font_size:s.fontSize};
                    })""")
                    check(f"{viewport}/{palette}/{theme}: all five notice variants rendered",len(notice_data)==5)
                    for item in notice_data:
                        fg=rgb_values(item["color"]);bg=rgb_values(item["background"])
                        if len(fg)!=1 or len(bg)!=1:
                            raise AssertionError("notice computed colors unavailable: "+item["kind"])
                        ratio=contrast(fg[0],bg[0])
                        check(f"{viewport}/{palette}/{theme}/{item['kind']}: text contrast >= 4.5:1",ratio>=4.5)
                        notices.append({"viewport":viewport,"palette":palette,"theme":theme,**item,"contrast":round(ratio,4),"threshold":4.5})

                    focus_measure(page,normal,viewport,palette,theme,"normal",False)
                    if viewport=="desktop":
                        focus_measure(page,normal,viewport,palette,theme,"hover",True)
                    focus_measure(page,active,viewport,palette,theme,"active",False)

                    filename=f"brd02-{viewport}-{palette}-{theme}.png"
                    page.screenshot(path=str(out/filename))
                    outputs.append(filename)

        if viewport=="mobile":
            page.keyboard.press("Escape")
            page.wait_for_function("""()=>!document.body.classList.contains('product-menu-open')""")
            toggle=page.locator(".shell-toggle")
            side=page.locator(".product-sidebar")
            expect(toggle).to_have_attribute("aria-expanded","false")
            expect(toggle).to_be_focused()
            check("mobile Escape returns focus to the menu trigger",toggle.evaluate("(el)=>document.activeElement===el"))
            check("mobile close removes modal semantics",side.get_attribute("role") is None and side.get_attribute("aria-modal") is None)
        check("no application API write requests during visual acceptance",not api_write_requests)
        check("read-only POST routes are limited to manage/list and manage/pending",all(x["path"] in read_only_post_paths for x in api_post_calls))
        check("no browser page errors",not page_errors)
        errors.extend(page_errors)
        check("all eight palette/theme combinations covered",len({(m["palette"],m["theme"]) for m in measurements})==8)
        check("desktop and mobile focus coverage recorded",{"desktop","mobile"}=={m["viewport"] for m in measurements})
        check("all five notice variants covered on both viewports",len(notices)==80)
        status="PASS"
        browser.close()
except Exception as exc:
    status="FAIL"
    errors.append(str(exc))
    raise
finally:
    write_receipt()
