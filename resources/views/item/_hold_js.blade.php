{{-- Spec 334: HOLD from /item/data, the same for /item and /item/photo. Inside the object of their component. --}}
      // { map: {item name: HOLD} } after a valid answer (also an empty one), else { error: why }. Anything else that comes
      // back, such as an error with JSON, a login page or a list that isn't one, says nothing about HOLD: it isn't 0.
      async fetchHold(range){
        let res, j;
        try {
          res = await fetch('{{ route('item.data') }}' + (range ? '?date_range=' + encodeURIComponent(range) : ''), {headers:{'Accept':'application/json'}});
        } catch (e) { return { error: 'no answer from the server' }; }
        if (!res.ok) return { error: 'HTTP ' + res.status };
        try { j = await res.json(); } catch (e) { return { error: 'the answer could not be read' }; }
        const valid = it => it && typeof it.item_name === 'string' && it.item_name.trim() !== '' && Number.isInteger(it.total_hold) && it.total_hold >= 0;
        if (!j || j.ok !== true || !Array.isArray(j.items) || !j.items.every(valid)) return { error: 'the answer is not valid' };
        const map = {};
        for (const it of j.items) map[it.item_name] = it.total_hold;
        return { map };
      },
