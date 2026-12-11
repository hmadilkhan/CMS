{{-- The Funding Manager's one editable field on the read-only department fields
     (ViewFields::canEnterMonitoringLink): shown while the link is empty, on the
     department the project is in now. Saves the Monitoring Link and nothing else. --}}
<div class="col-sm-6 mb-3">
    <label for="monitoring_link_entry" class="form-label">Monitoring Link</label>
    <form wire:submit.prevent="saveMonitoringLink" class="d-flex gap-2">
        <input class="form-control" type="text" id="monitoring_link_entry" wire:model="monitoringLink"
            placeholder="https://...">
        <button type="submit" class="btn btn-primary text-nowrap" wire:loading.attr="disabled"
            wire:target="saveMonitoringLink">
            <i class="icofont-save"></i> Save
        </button>
    </form>
    @error('monitoringLink')
        <div class="text-danger message mt-2">{{ $message }}</div>
    @enderror
</div>
