{{-- File picker inside a fileDrop() form: $name (input name, e.g. reports[]), $hint (text in the box). --}}
<div @dragover.prevent @drop.prevent="add($event.dataTransfer.files)" @click="$refs.fileInput.click()"
     @keydown.enter.prevent="$refs.fileInput.click()" tabindex="0" role="button"
     class="mt-1 flex min-h-[3.5rem] cursor-pointer items-center justify-center gap-2 rounded-lg border-2 border-dashed border-gray-300 bg-white px-3 py-3 text-center text-sm text-gray-600 hover:border-blue-400 hover:bg-blue-50">
  <i class="fa-solid fa-paperclip text-gray-400"></i> {{ $hint }}
</div>
<input type="file" name="{{ $name }}" multiple accept=".jpg,.jpeg,.png,.webp,.pdf" x-ref="fileInput" class="hidden" @change="add($event.target.files)">
<div class="mt-2 flex flex-wrap gap-2" x-show="files.length" x-cloak>
  <template x-for="(f, i) in files" :key="i">
    <div class="relative">
      <template x-if="isImg(f)"><img :src="thumb(f)" alt="" class="h-16 w-16 rounded-lg border border-gray-200 object-cover"></template>
      <template x-if="!isImg(f)"><div class="grid h-16 w-16 place-items-center rounded-lg border border-gray-200 bg-gray-50 text-xs text-gray-500">PDF</div></template>
      <button type="button" @click.stop="remove(i)" aria-label="Remove file"
              class="absolute -right-2 -top-2 grid h-6 w-6 place-items-center rounded-full bg-red-500 text-xs text-white shadow"><i class="fa-solid fa-xmark"></i></button>
    </div>
  </template>
</div>
