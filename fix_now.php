<?php
/**
 * fix_now.php - Auto-corrige o index.html no servidor
 * Acesse: https://seusite.com/fix_now.php?token=fix123
 */
if (($_GET['token']??'') !== 'fix123') { die('token?'); }

$file = __DIR__ . '/admin.html';
if (!file_exists($file)) $file = __DIR__ . '/index.html';
if (!file_exists($file)) { die('admin.html ou index.html não encontrado em ' . __DIR__); }

$html = file_get_contents($file);
$original_size = strlen($html);
$fixes = [];

// ── FIX 1: Garante que .ov.on tenha display:flex ──────────────
if (strpos($html, '.ov.on{display:flex') === false && strpos($html, '.ov.on {display:flex') === false) {
    // Encontra a regra .ov existente e garante o .on
    if (strpos($html, '.ov{') !== false) {
        $html = str_replace('.ov{', '.ov{display:none;', $html);
        // Adiciona a regra .on se não existir
        if (strpos($html, '.ov.on') === false) {
            $html = str_replace('.ov{display:none;', '.ov{display:none;}.ov.on{display:flex;align-items:center;justify-content:center;', $html);
            $fixes[] = 'CSS .ov.on adicionado';
        }
    }
}

// ── FIX 2: Garante que o modal m-bc-new existe ─────────────────
if (strpos($html, 'id="m-bc-new"') === false) {
    $fixes[] = 'ERRO: modal m-bc-new não encontrado no arquivo!';
} else {
    $fixes[] = 'Modal m-bc-new: OK';
}

// ── FIX 3: Injeta JS de emergência que garante o botão funcionar ──
$emergency_js = '
<script id="emergency-fix">
// FIX EMERGENCIAL - garante bcOpenNew e modal funcionando
(function() {
  function waitReady(fn) {
    if (document.readyState === "complete") fn();
    else window.addEventListener("load", fn);
  }
  waitReady(function() {
    // Garante openM/closeM
    window.openM = function(id) {
      var el = document.getElementById(id);
      if (el) { el.style.display = "flex"; el.style.position = "fixed"; el.style.inset = "0"; el.style.background = "rgba(15,20,50,.55)"; el.style.zIndex = "9999"; el.style.alignItems = "center"; el.style.justifyContent = "center"; el.style.padding = "20px"; el.classList.add("on"); }
      else { alert("Modal #" + id + " não encontrado!"); }
    };
    window.closeM = function(id) {
      var el = document.getElementById(id);
      if (el) { el.style.display = "none"; el.classList.remove("on"); }
    };
    // Fecha ao clicar fora
    document.addEventListener("click", function(e) {
      if (e.target && e.target.style && e.target.style.position === "fixed" && e.target.classList.contains("on")) {
        closeM(e.target.id);
      }
    });
    // Garante bcOpenNew
    if (typeof window.bcOpenNew !== "function") {
      window.bcOpenNew = function() {
        window.BC_CONTACTS = window.BC_CONTACTS || [];
        window.BC_TYPE = "text";
        ["bc-nome","bc-content","bc-media-url","bc-caption","bc-filename"].forEach(function(id) {
          var e = document.getElementById(id); if(e) e.value = "";
        });
        var bs = document.getElementById("bc-sched"); if(bs) bs.value = "";
        var bi = document.getElementById("bc-import-area"); if(bi) bi.style.display = "none";
        var bm = document.getElementById("bc-mapping"); if(bm) bm.style.display = "none";
        var bp = document.getElementById("bc-import-progress"); if(bp) bp.style.display = "none";
        var bt = document.getElementById("bc-contacts-table"); if(bt) bt.style.display = "none";
        var cc = document.getElementById("bc-contact-count"); if(cc) cc.textContent = "0 contatos";
        // Carrega terminais
        if (typeof loadTermsForSel === "function") loadTermsForSel();
        else if (typeof api === "function") {
          api("GET", "/terminals").then(function(r) {
            if (!r || !r.data) return;
            var sel = document.getElementById("bc-term");
            if (sel) sel.innerHTML = r.data.map(function(t) { return "<option value=\"" + t.id + "\">" + t.name + "</option>"; }).join("");
          });
        }
        // Seta tipo texto
        ["text","image","audio","video","document"].forEach(function(tp) {
          var btn = document.getElementById("bct-" + tp);
          if (btn) btn.className = (tp==="text") ? "btn btn-p btn-sm" : "btn btn-g btn-sm";
        });
        var ta = document.getElementById("bc-text-area");  if(ta) ta.style.display = "";
        var ma = document.getElementById("bc-media-area"); if(ma) ma.style.display = "none";
        var da = document.getElementById("bc-doc-area");   if(da) da.style.display = "none";
        openM("m-bc-new");
      };
    }
    // Reconecta botão Nova Campanha
    document.querySelectorAll("[onclick*=\"bcOpenNew\"]").forEach(function(btn) {
      var newBtn = btn.cloneNode(true);
      newBtn.onclick = function(e) { e.stopPropagation(); bcOpenNew(); };
      btn.parentNode.replaceChild(newBtn, btn);
    });
    console.log("FIX EMERGENCIAL: bcOpenNew pronto. Modal m-bc-new:", document.getElementById("m-bc-new") ? "ENCONTRADO" : "NÃO ENCONTRADO");
  });
})();
</script>
';

// Remove fix anterior se já existir
$html = preg_replace('/<script id="emergency-fix">.*?<\/script>/s', '', $html);

// Injeta antes de </body>
if (strpos($html, '</body>') !== false) {
    $html = str_replace('</body>', $emergency_js . '</body>', $html);
    $fixes[] = 'JS emergencial injetado';
} else {
    $html .= $emergency_js;
    $fixes[] = 'JS emergencial adicionado ao final';
}

// ── Salva ──────────────────────────────────────────────────────
$bytes = file_put_contents($file, $html);
$new_size = strlen($html);

echo '<html><head><meta charset="UTF-8"><style>body{font-family:monospace;padding:20px;background:#0f172a;color:#94a3b8} .ok{color:#34d399} .err{color:#f87171} h2{color:#fff}</style></head><body>';
echo '<h2>🔧 Fix Executado</h2>';
echo '<p>Arquivo: <span style="color:#7dd3fc">' . $file . '</span></p>';
echo '<p>Tamanho original: ' . number_format($original_size) . ' bytes → Novo: ' . number_format($new_size) . ' bytes</p>';
echo '<p>Gravado: ' . ($bytes ? '<span class="ok">' . number_format($bytes) . ' bytes ✅</span>' : '<span class="err">ERRO ao gravar ❌</span>') . '</p>';
echo '<h2>Fixes aplicados:</h2><ul>';
foreach ($fixes as $f) echo '<li class="ok">' . htmlspecialchars($f) . '</li>';
echo '</ul>';
echo '<hr><p>Agora acesse o sistema e teste o botão Nova Campanha.</p>';

// Mostra diagnóstico rápido do HTML resultante
$modal_ok = strpos($html, 'id="m-bc-new"') !== false;
$script_ok = strpos($html, 'bcOpenNew') !== false;
echo '<h2>Diagnóstico:</h2>';
echo '<p>Modal #m-bc-new: ' . ($modal_ok ? '<span class="ok">✅ Presente</span>' : '<span class="err">❌ AUSENTE</span>') . '</p>';
echo '<p>bcOpenNew no HTML: ' . ($script_ok ? '<span class="ok">✅ Presente</span>' : '<span class="err">❌ AUSENTE</span>') . '</p>';
echo '</body></html>';
