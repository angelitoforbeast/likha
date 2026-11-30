{{-- Aggregate metric cells for an ITEM row. Expects Alpine `A` (aggregate object
     from aggOf()/itemGroups()) and `col` in scope. Same columns + formatting as
     owner/private's TOTAL row — weighted ratios, summed additive. --}}
<template x-if="col.id==='adspent'">
  <span x-text="{{ $moneyFn ?? 'money' }}(A.adspent)"></span>
</template>
<template x-if="col.id==='orders'">
  <span x-text="num(A.orders)"></span>
</template>
<template x-if="col.id==='orders_1d'">
  <span x-text="num(A.orders_last_day)"></span>
</template>
<template x-if="col.id==='cpp'">
  <span style="color:#475569;" x-text="{{ $mdFn ?? 'md' }}(A.cpp)"></span>
</template>
<template x-if="col.id==='proceed'">
  <span x-text="num(A.proceed_orders)"></span>
</template>
<template x-if="col.id==='pcpp'">
  <span style="color:#475569;" x-text="{{ $mdFn ?? 'md' }}(A.proceed_cpp)"></span>
</template>
<template x-if="col.id==='tcpr'">
  <span x-text="(A.orders > 0) ? ((1 - A.proceed_orders / A.orders) * 100).toFixed(1) + '%' : '—'"></span>
</template>
<template x-if="col.id==='breakeven_cpp'">
  <span style="color:#cbd5e1;">—</span>
</template>
<template x-if="col.id==='proj_profit'">
  <span style="font-weight:700;" x-text="{{ $mdFn ?? 'md' }}(A.projected_profit)"></span>
</template>
<template x-if="col.id==='per_order'">
  <span style="color:#111;" x-text="{{ $mdFn ?? 'md' }}(A.proj_profit_per_order)"></span>
</template>
<template x-if="col.id==='np_per_order'">
  <span style="color:#111;font-weight:700;" x-text="A.np_per_order != null ? {{ $mdFn ?? 'md' }}(A.np_per_order) : '—'"></span>
</template>
<template x-if="col.id==='np_per_order_3d'">
  <span style="font-weight:700;color:#111;" x-text="A.np_per_order_3d != null ? {{ $mdFn ?? 'md' }}(A.np_per_order_3d) : '—'"></span>
</template>
<template x-if="col.id==='np_per_order_7d'">
  <span style="font-weight:700;color:#111;" x-text="A.np_per_order_7d != null ? {{ $mdFn ?? 'md' }}(A.np_per_order_7d) : '—'"></span>
</template>
<template x-if="col.id==='np_per_order_1m'">
  <span style="font-weight:700;color:#111;" x-text="A.np_per_order_1m != null ? {{ $mdFn ?? 'md' }}(A.np_per_order_1m) : '—'"></span>
</template>
<template x-if="col.id==='proj_pct'">
  <span style="font-weight:700;color:#111;" x-text="A.proj_pct!=null ? A.proj_pct.toFixed(1)+'%' : '—'"></span>
</template>
<template x-if="col.id==='proj_pct_1d'">
  <span style="font-weight:700;color:#111;" x-text="A.proj_pct_1d!=null ? A.proj_pct_1d.toFixed(1)+'%' : '—'"></span>
</template>
<template x-if="col.id==='proj_pct_3d'">
  <span style="font-weight:700;color:#111;" x-text="A.proj_pct_3d!=null ? A.proj_pct_3d.toFixed(1)+'%' : '—'"></span>
</template>
<template x-if="col.id==='proj_pct_7d'">
  <span style="font-weight:700;color:#111;" x-text="A.proj_pct_7d!=null ? A.proj_pct_7d.toFixed(1)+'%' : '—'"></span>
</template>
<template x-if="col.id==='proj_prof_1d'">
  <span style="font-weight:700;" x-text="{{ $mdFn ?? 'md' }}(A.projected_profit_last_day)"></span>
</template>
<template x-if="col.id==='proj_prof_3d'">
  <span style="font-weight:700;" x-text="{{ $mdFn ?? 'md' }}(A.projected_profit_last_3d)"></span>
</template>
<template x-if="col.id==='proj_prof_7d'">
  <span style="font-weight:700;" x-text="{{ $mdFn ?? 'md' }}(A.projected_profit_last_7d)"></span>
</template>
{{-- HOLD sa item level = jnt/hold value (row.hold), para tugma sa badge (hindi
     yung owner/private hold_units snapshot na iba ang source). --}}
<template x-if="col.id==='hold'">
  <span style="color:#7c2d12;font-weight:700;" x-text="holdLoaded ? Number(row.hold||0).toLocaleString() : '…'"></span>
</template>
{{-- RTS / DEL / INT sa item level = aggregate ng page values (ratio-of-sums):
     summed counts, % = cnt ÷ summed jnt_total. Kaparehong stacked layout ng page
     cell (jnt_rdt). Sinusunod ang col.members (kung alin ang naka-check). --}}
@if(!empty($rdtOneLine))
{{-- Isang linya (RTS, DEL, INT) para manatiling mababa ang row; ang pangalan at bilang ay nasa tooltip ng bawat value. --}}
<template x-if="col.id==='jnt_rdt'">
  <div class="spl-rdt">
    <template x-if="col.members && col.members.includes('jnt_rts')">
      <span :style="A.jnt_rts_pct==null?'color:#cbd5e1':'color:#111;font-weight:700'"
            :title="A.jnt_rts_pct!=null ? 'RTS ' + A.jnt_rts_pct.toFixed(1) + '% (' + A.jnt_rts_cnt + ')' : 'RTS —'"
            x-text="A.jnt_rts_pct!=null ? A.jnt_rts_pct.toFixed(1)+'%' : '—'"></span>
    </template>
    <template x-if="col.members && col.members.includes('jnt_del')">
      <span :style="A.jnt_del_pct==null?'color:#cbd5e1':'color:#111;font-weight:600'"
            :title="A.jnt_del_pct!=null ? 'DEL ' + A.jnt_del_pct.toFixed(1) + '% (' + A.jnt_del_cnt + ')' : 'DEL —'"
            x-text="A.jnt_del_pct!=null ? A.jnt_del_pct.toFixed(1)+'%' : '—'"></span>
    </template>
    <template x-if="col.members && col.members.includes('jnt_transit')">
      <span :style="A.jnt_transit_pct==null?'color:#cbd5e1':'color:#111;font-weight:600'"
            :title="A.jnt_transit_pct!=null ? 'INT ' + A.jnt_transit_pct.toFixed(1) + '% (' + A.jnt_transit_cnt + ')' : 'INT —'"
            x-text="A.jnt_transit_pct!=null ? A.jnt_transit_pct.toFixed(1)+'%' : '—'"></span>
    </template>
  </div>
</template>
@else
<template x-if="col.id==='jnt_rdt'">
  <table style="border-collapse:collapse;font-size:11px;margin:0 auto;">
    <tbody>
      <template x-if="col.members && col.members.includes('jnt_rts')">
        <tr>
          <td style="padding:1px 6px;text-align:left;color:#94a3b8;font-size:9px;font-weight:700;letter-spacing:0.04em;">RTS</td>
          <td style="padding:1px 6px;text-align:right;border-left:1px solid #cbd5e1;" :style="A.jnt_rts_pct==null?'color:#cbd5e1':'color:#111;font-weight:700'"
              x-text="A.jnt_rts_pct!=null ? A.jnt_rts_pct.toFixed(1)+'%' : '—'"></td>
          <td style="padding:1px 6px;text-align:right;border-left:1px solid #cbd5e1;color:#64748b;"
              x-text="A.jnt_rts_pct!=null ? A.jnt_rts_cnt : ''"></td>
        </tr>
      </template>
      <template x-if="col.members && col.members.includes('jnt_del')">
        <tr>
          <td style="padding:1px 6px;text-align:left;color:#94a3b8;font-size:9px;font-weight:700;letter-spacing:0.04em;">DEL</td>
          <td style="padding:1px 6px;text-align:right;border-left:1px solid #cbd5e1;" :style="A.jnt_del_pct==null?'color:#cbd5e1':'color:#111;font-weight:600'"
              x-text="A.jnt_del_pct!=null ? A.jnt_del_pct.toFixed(1)+'%' : '—'"></td>
          <td style="padding:1px 6px;text-align:right;border-left:1px solid #cbd5e1;color:#64748b;"
              x-text="A.jnt_del_pct!=null ? A.jnt_del_cnt : ''"></td>
        </tr>
      </template>
      <template x-if="col.members && col.members.includes('jnt_transit')">
        <tr>
          <td style="padding:1px 6px;text-align:left;color:#94a3b8;font-size:9px;font-weight:700;letter-spacing:0.04em;">INT</td>
          <td style="padding:1px 6px;text-align:right;border-left:1px solid #cbd5e1;" :style="A.jnt_transit_pct==null?'color:#cbd5e1':'color:#111;font-weight:600'"
              x-text="A.jnt_transit_pct!=null ? A.jnt_transit_pct.toFixed(1)+'%' : '—'"></td>
          <td style="padding:1px 6px;text-align:right;border-left:1px solid #cbd5e1;color:#64748b;"
              x-text="A.jnt_transit_pct!=null ? A.jnt_transit_cnt : ''"></td>
        </tr>
      </template>
    </tbody>
  </table>
</template>
@endif
{{-- Individual (un-merged) jnt columns — kung hiwalay na ipinapakita sa settings. --}}
<template x-if="col.id==='jnt_rts'">
  <span :style="A.jnt_rts_pct==null?'color:#cbd5e1;font-size:11px':'color:#111;font-weight:700;font-size:12px'"
        x-text="A.jnt_rts_pct!=null ? A.jnt_rts_pct.toFixed(1)+'%('+A.jnt_rts_cnt+')' : '—'"></span>
</template>
<template x-if="col.id==='jnt_del'">
  <span :style="A.jnt_del_pct==null?'color:#cbd5e1;font-size:11px':'color:#111;font-size:12px'"
        x-text="A.jnt_del_pct!=null ? A.jnt_del_pct.toFixed(1)+'%('+A.jnt_del_cnt+')' : '—'"></span>
</template>
<template x-if="col.id==='jnt_transit'">
  <span :style="A.jnt_transit_pct==null?'color:#cbd5e1;font-size:11px':'color:#111;font-size:12px'"
        x-text="A.jnt_transit_pct!=null ? A.jnt_transit_pct.toFixed(1)+'%('+A.jnt_transit_cnt+')' : '—'"></span>
</template>
{{-- Item-level na columns galing sa /item/stock (x-text lang, walang x-html).
     Base-item numbers ang stock/DOI/order; pareho sa lahat ng variant (tooltip ang nagsasabi). --}}
<template x-if="col.id==='item_val'">
  <span :title="stockTip('ITEM VAL.: halaga ng isang piraso (cogs) hanggang sa huling petsa ng range', stockFor(row.item_name))">
    <template x-if="stockPending()"><span style="color:#94a3b8;">…</span></template>
    <template x-if="!stockPending() && itemValue(row.item_name) !== null">
      <span>
        <span style="color:#111;" x-text="{{ $moneyFn ?? 'money' }}(itemValue(row.item_name))"></span>
        <div style="font-size:9px;color:#cbd5e1;font-weight:400;">cogs</div>
      </span>
    </template>
    <template x-if="!stockPending() && itemValue(row.item_name) === null">
      <span style="color:#fca5a5;font-style:italic;font-size:11px;">—</span>
    </template>
  </span>
</template>
@if($effectiveIsCEO)
<template x-if="col.id==='item_val_ceo'">
  <span :title="stockTip('ITEM VAL. (CEO): halaga ng isang piraso (cogs CEO) hanggang sa huling petsa ng range', stockFor(row.item_name))">
    <template x-if="stockPending()"><span style="color:#94a3b8;">…</span></template>
    <template x-if="!stockPending() && itemValueCeo(row.item_name) !== null">
      <span>
        <span style="color:#111;" x-text="{{ $moneyFn ?? 'money' }}(itemValueCeo(row.item_name))"></span>
        <div style="font-size:9px;color:#cbd5e1;font-weight:400;">cogs</div>
      </span>
    </template>
    <template x-if="!stockPending() && itemValueCeo(row.item_name) === null">
      <span style="color:#fca5a5;font-style:italic;font-size:11px;">—</span>
    </template>
  </span>
</template>
@endif
<template x-if="col.id==='category'">
  <span :title="stockTip('Category ng item na ito', stockFor(row.item_name))">
    <span x-show="stockPending()" style="color:#94a3b8;">…</span>
    @if(!empty($canSupplierWork))
    {{-- CEO: palitan ang category (para sa lahat ng variant ng base item). --}}
    <span x-show="!stockPending()" @click.stop title="para sa lahat ng variant ng item na ito">
      <select aria-label="Category ng item" :disabled="stockEdit.saving"
              @change="saveCategory(row.item_name, $event.target.value, $event.target)"
              style="border:1px solid #cbd5e1;border-radius:5px;padding:2px 4px;font-size:11px;max-width:140px;">
        <option value="" :selected="!stockFor(row.item_name)?.category_id">— wala —</option>
        <template x-for="c in stock.categories" :key="'cc-'+c.id">
          <option :value="String(c.id)" :selected="String(c.id) === String(stockFor(row.item_name)?.category_id)" x-text="c.name"></option>
        </template>
        <option value="__new">+ bagong category</option>
      </select>
      <template x-if="stockEdit.key === supKey(row.item_name) && stockEdit.mode === 'cat'">
        <div style="margin-top:3px;display:flex;gap:4px;align-items:center;">
          <input type="text" maxlength="60" aria-label="Bagong category" x-model="stockEdit.newCat"
                 @keydown.enter.stop.prevent="saveNewCategory(row.item_name, stockEdit.newCat)"
                 style="border:1px solid #cbd5e1;border-radius:5px;padding:2px 5px;font-size:11px;width:110px;">
          <button type="button" :disabled="stockEdit.saving" @click.stop="saveNewCategory(row.item_name, stockEdit.newCat)"
                  style="border:0;border-radius:5px;padding:3px 8px;font-size:10px;font-weight:700;cursor:pointer;background:#4f46e5;color:#fff;">Save</button>
          <button type="button" :disabled="stockEdit.saving" @click.stop="cancelNewCategory(row.item_name, $el.closest('span[title]').querySelector('select'))"
                  style="border:0;border-radius:5px;padding:3px 8px;font-size:10px;font-weight:700;cursor:pointer;background:#e2e8f0;color:#334155;">Cancel</button>
        </div>
      </template>
      <div x-show="stockEdit.key === supKey(row.item_name) && stockEdit.mode === 'cat' && stockEdit.error"
           style="font-size:10px;color:#b91c1c;font-weight:600;" x-text="stockEdit.error"></div>
    </span>
    @else
    <span x-show="!stockPending()" style="font-weight:600;" x-text="stockFor(row.item_name)?.category || '—'"></span>
    @endif
  </span>
</template>
<template x-if="col.id==='stock'">
  <span :title="ilNoStock(row.item_name) ? ilNoStockTip(row.item_name) : stockTip('ilang piraso ang natitira (natanggap na PO bawas ang nai-ship) mula ' + (stock.start || 'START'), stockFor(row.item_name))">
    <span x-show="stockPending()" style="color:#94a3b8;">…</span>
    {{-- Nexus mode, walang numero ng stock: "Not in Nexus" (o "Nexus not synced yet"), hindi "0" galing sa num(null). --}}
    <span x-show="!stockPending()" :class="ilNoStock(row.item_name) ? 'il-muted' : ''"
          x-text="ilNoStock(row.item_name) || ((stock.ready && stockFor(row.item_name)) ? num(stockFor(row.item_name).stock) : '—')"></span>
    <template x-if="stock.ready && stockFor(row.item_name)?.stock_needs_count">
      <div style="font-size:9px;color:#b45309;font-weight:600;"
           :title="'may stock na hindi nabilang bago ang ' + stock.start">bilangin</div>
    </template>
  </span>
</template>
<template x-if="col.id==='incoming'">
  <span :title="stockTip('mga naka-order sa supplier na hindi pa dumarating/nabibilang', stockFor(row.item_name))">
    <span x-show="stockPending()" style="color:#94a3b8;">…</span>
    <span x-show="!stockPending()" x-text="stockFor(row.item_name) ? num(stockFor(row.item_name).incoming) : '—'"></span>
  </span>
</template>
<template x-if="col.id==='units_per_day'">
  <span :title="stockTip('average na nabentang piraso kada araw (huling 14 araw; huling 7 araw kung Scaling na kumikita)', stockFor(row.item_name))">
    <span x-show="stockPending()" style="color:#94a3b8;">…</span>
    <span x-show="!stockPending()" x-text="stockSet(row.item_name) ? Number(stockSet(row.item_name).units_per_day).toFixed(1) : '—'"></span>
  </span>
</template>
<template x-if="col.id==='doi'">
  <span :title="ilNoStock(row.item_name) ? ilNoStockTip(row.item_name) : stockTip('ilang araw pa tatagal ang stock + paparating, bawas ang HOLD. Pula: mauubos bago dumating ang order. Dilaw: malapit na. Berde: ok pa. Abo: walang benta, o mas mababa sa 0.5 kada araw.', stockFor(row.item_name))">
    <span x-show="stockPending()" style="color:#94a3b8;">…</span>
    <span x-show="!stockPending()">
      <span :class="ilNoStock(row.item_name) ? 'il-muted' : ''" :style="'font-weight:700;color:' + (ilNoStock(row.item_name) ? '#94a3b8' : doiColour(stockSet(row.item_name)))" x-text="ilNoStock(row.item_name) ? '—' : doiText(stockSet(row.item_name))"></span>
      <template x-if="stockFor(row.item_name)">
        @if(!empty($canSupplierWork))
        <div @if(!empty($rdtOneLine))class="spl-lead" @endif@click.stop>
          <button type="button" title="Lead = ilang araw bago dumating ang order; palugit = dagdag na araw na reserba — i-click para palitan (para sa lahat ng variant ng item na ito)"
                  x-show="!(stockEdit.key === supKey(row.item_name) && stockEdit.mode === 'sup')"
                  @click.stop="openStockEdit(row.item_name, stockFor(row.item_name))"
                  style="background:none;border:0;padding:0;cursor:pointer;font-size:9px;color:#6366f1;font-weight:400;text-decoration:underline;"
                  x-text="leadLine(row.item_name)"></button>
          <template x-if="stockEdit.key === supKey(row.item_name) && stockEdit.mode === 'sup'">
            <div style="display:flex;flex-wrap:wrap;gap:4px;align-items:center;font-size:10px;font-weight:400;" title="para sa lahat ng variant ng item na ito">
              <label>lead <input type="number" min="0" max="255" step="1" x-model="stockEdit.lead"
                                 style="width:52px;border:1px solid #cbd5e1;border-radius:5px;padding:2px 4px;font-size:11px;"></label>
              <label>palugit <input type="number" min="0" max="255" step="1" x-model="stockEdit.safety"
                                    placeholder="blank = default ng lifecycle" title="blank = default ng lifecycle"
                                    style="width:52px;border:1px solid #cbd5e1;border-radius:5px;padding:2px 4px;font-size:11px;"></label>
              <span style="font-size:9px;color:#94a3b8;">blank = default ng lifecycle</span>
              <button type="button" :disabled="stockEdit.saving" @click.stop="saveSupplySettings(row.item_name, stockEdit.lead, stockEdit.safety)"
                      style="border:0;border-radius:5px;padding:3px 8px;font-size:10px;font-weight:700;cursor:pointer;background:#4f46e5;color:#fff;">Save</button>
              <button type="button" :disabled="stockEdit.saving" @click.stop="closeStockEdit()"
                      style="border:0;border-radius:5px;padding:3px 8px;font-size:10px;font-weight:700;cursor:pointer;background:#e2e8f0;color:#334155;">Cancel</button>
            </div>
          </template>
          <div x-show="stockEdit.key === supKey(row.item_name) && stockEdit.mode === 'sup' && stockEdit.error"
               style="font-size:10px;color:#b91c1c;font-weight:600;" x-text="stockEdit.error"></div>
        </div>
        @else
        <div style="font-size:9px;color:#94a3b8;font-weight:400;" title="Lead = ilang araw bago dumating ang order; palugit = dagdag na araw na reserba"
             x-text="leadLine(row.item_name)"></div>
        @endif
      </template>
    </span>
  </span>
</template>
<template x-if="col.id==='order_qty'">
  <span :title="ilNoStock(row.item_name) ? ilNoStockTip(row.item_name) : stockTip(orderTip(row.item_name), stockFor(row.item_name))">
    <span x-show="stockPending()" style="color:#94a3b8;">…</span>
    <span x-show="!stockPending()" :class="ilNoStock(row.item_name) ? 'il-muted' : ''">
      <span style="font-weight:800;" x-text="stockSet(row.item_name) && stockSet(row.item_name).order_qty != null ? num(stockSet(row.item_name).order_qty) : '—'"></span>
      <template x-if="stockSet(row.item_name)">
        <div style="font-size:9px;color:#64748b;font-weight:400;" :title="ilNoStock(row.item_name) ? ilNoStockTip(row.item_name) : 'Huling araw na pwedeng umorder para hindi maubusan, base sa lead time'" x-text="orderByText(stockSet(row.item_name))"></div>
      </template>
      <template x-if="ilNoStock(row.item_name)">
        <div style="font-size:9px;color:#64748b;font-weight:600;" x-text="ilNoStock(row.item_name) + ': stock 0 ang gamit'"></div>
      </template>
    </span>
  </span>
</template>
{{-- LIFECYCLE (item rows lang): badge = lifecycle_label (+ " · lugi" kung lugi set ang napili, + "(manual)" kung override). --}}
<template x-if="col.id==='lifecycle'">
  <span :title="stockTip(lifecycleTip(row.item_name), stockFor(row.item_name))">
    <span x-show="stockPending()" style="color:#94a3b8;">…</span>
    <span x-show="!stockPending()">
      <template x-if="stockFor(row.item_name)">
        <span>
          <span :style="lifecycleStyle(stockFor(row.item_name).lifecycle)" x-text="lifecycleBadgeText(row.item_name)"></span>
          <template x-if="stockFor(row.item_name).lifecycle_auto === false">
            <span title="Ikaw ang nagtakda ng lifecycle na ito sa Supply page; hindi awtomatiko" style="font-size:9px;color:#64748b;font-weight:400;">(manual)</span>
          </template>
        </span>
      </template>
      <template x-if="!stockFor(row.item_name)"><span style="color:#94a3b8;">—</span></template>
    </span>
  </span>
</template>
{{-- Per-page-only columns (Promo, Price, Set RTS%, Item Val., etc.)
     — blank sa item aggregate row, tulad ng TOTAL row ng owner/private. --}}
<template x-if="!['adspent','orders','orders_1d','cpp','proceed','pcpp','tcpr','breakeven_cpp','proj_profit','per_order','np_per_order','np_per_order_3d','np_per_order_7d','np_per_order_1m','proj_pct','proj_pct_1d','proj_pct_3d','proj_pct_7d','proj_prof_1d','proj_prof_3d','proj_prof_7d','hold','jnt_rdt','jnt_rts','jnt_del','jnt_transit','item_val','item_val_ceo','category','stock','incoming','units_per_day','doi','order_qty','lifecycle'].includes(col.id)">
  <span></span>
</template>
