@csrf
<button
    type="submit"
    name="branch_id"
    value="{{ $branchOption->id }}"
    class="mt-1 w-full rounded-md border border-[#E2E8F0] px-3 py-2 text-left text-sm text-slate-600 hover:bg-[#F1F5F9]"
>
    {{ $branchOption->name }}
</button>
