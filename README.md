# Lord12 Online (web)

Kien truc dung (24/12/2026, sua loi khong ket noi duoc InfinityFree):
he chong bot cua InfinityFree (trang aes.js dat cookie __test) chan moi
fetch cross-origin tu github.io sang 12lord.gamer.free — preflight
OPTIONS nhan trang HTML khong header CORS, trinh duyet bao
"Failed to fetch", request khong toi api.php. AJAX cung domain la
duong duoc ho tro, nen:

- Trang choi game + trang quan ly nam tren chinh 12lord.gamer.free
  (htdocs InfinityFree): `infinityfree/index.html` +
  `infinityfree/admin.html`, goi `api.php` cung domain. InfinityFree
  chi ton 1 hit/trang + cac luot goi api.php.
- GitHub Pages (repo nay) chi chua file nang: `assets-data*.js` (anh
  base64) + bundle `assets/index-*.js/css`, trang tren InfinityFree
  nap bang the script/link thuong. `index.html`/`admin.html` o goc
  repo chi chuyen huong ve 12lord.gamer.free.
- Backend PHP/MySQL o `infinityfree/` (api.php cung cac file .php),
  upload len htdocs cung index.html/admin.html.

Ban test tren Muse van la noi sua va kiem chung truoc; repo nay nhan
ban tinh da dong goi tu ban test. Dong goi ban moi phai cap nhat ten
bundle trong `infinityfree/index.html` va version PHP khop BUILD_VERSION.

Trang quan ly server tach rieng khoi trang choi game:
12lord.gamer.free/admin.html, dang nhap bang mat khau admin rieng,
goi action `admin` vao `admin.php` cung domain. Mat khau admin chi
luu bam `admin_pass_hash` trong `api_config.php` tren host, khong co
mat khau mac dinh.

Ban hien tai: `25.12-xephang`, bundle `assets/index-4b9psg5f.js` (giu bundle cu cho may con cache). Day bundle len Pages truoc, roi moi upload ca 2 zip InfinityFree (index.html + PHP cung version). Ban nay them menu Bang Xep Hang (Tu Vi cap+EXP, Danh Vong Thang+Thua, top 10, top 1-3 toan hinh tren be do, hang nguoi xem), PHP them ranking.php port tu ban test. Chi tiet o infinityfree/README.md.

SEO 25/12: trang choi + `gioi-thieu.html`/`robots.txt`/`sitemap.xml`/
`favicon.png`/`og-lord12.jpg` o `infinityfree/` (zip trang choi 7 file),
`index.html` chuyen huong o goc repo dat canonical ve 12lord.gamer.free.
Dot SEO khong doi bundle/version; ban 25.12-12lord doi ten o tren. Chi tiet o infinityfree/README.md.
