<x-app-layout>
    <x-slot name="pagetitle">{{ $pageTitle }}</x-slot>
    <x-slot name="csscustom">
        <style>
            .pm-select2 + .select2-container { width: 100% !important; }
            .pm-select2 + .select2-container .select2-selection--multiple { min-height: 38px; border-color: #ced4da; }
            .pm-select2 + .select2-container .select2-selection__rendered { padding: 2px 6px; }
            .pm-rich-surface { border-color: #ced4da; }
            .pm-rich-surface .ql-editor { min-height: 220px; font-size: 14px; }
            .pm-rich-surface .ql-editor img { max-width: 100%; height: auto; }
            .pm-rich-toolbar .ql-attach { width: auto; padding: 3px 7px; }
        </style>
    </x-slot>
    <x-slot name="jscustom">
        <script>
            $(function () {
                const project = $('#pm-project');
                const assignees = $('#pm-assignees').select2({
                    theme: 'bootstrap-5',
                    width: '100%',
                    placeholder: 'Pilih assignee dari member project',
                    closeOnSelect: false,
                });

                function syncAssigneeOptions() {
                    const projectId = String(project.val() || '');
                    const descriptionEditor = document.querySelector('#pm-description')?.closest('.pm-rich-editor');
                    if (descriptionEditor && !descriptionEditor.dataset.taskId) {
                        descriptionEditor.dataset.projectId = projectId;
                    }
                    const selected = assignees.val() || [];
                    const allowed = [];

                    assignees.find('option').each(function () {
                        const availableProjects = String($(this).data('projects') || '').split(',');
                        const available = availableProjects.includes(projectId);
                        $(this).prop('disabled', !available);
                        if (available) allowed.push(String($(this).val()));
                    });

                    assignees.val(selected.filter(id => allowed.includes(String(id)))).trigger('change.select2');
                }

                project.on('change', syncAssigneeOptions);
                syncAssigneeOptions();
            });
        </script>
        @include('pm.partials.rich-editor-script')
    </x-slot>
    <div class="app-content-header"><div class="container-fluid"><h3 class="mb-0"><i class="bi bi-check2-square me-2"></i>{{ $pageTitle }}</h3></div></div>
    <div class="app-content"><div class="container-fluid"><div class="row"><div class="col-xl-9"><div class="card shadow-sm"><div class="card-body"><form id="pm-task-form" method="POST" action="{{ $action }}">@csrf @method($method)
        <div class="row g-3"><div class="col-md-8"><label class="form-label">Judul tugas</label><input name="title" value="{{ old('title', $task->title) }}" class="form-control @error('title') is-invalid @enderror" required maxlength="180">@error('title')<div class="invalid-feedback">{{ $message }}</div>@enderror</div><div class="col-md-4"><label class="form-label">Prioritas</label><select name="priority" class="form-select">@foreach($priorityLabels as $value => $label)<option value="{{ $value }}" @selected(old('priority', $task->priority) === $value)>{{ $label }}</option>@endforeach</select></div>
        <div class="col-md-6"><label class="form-label">Project</label><select name="project_id" id="pm-project" class="form-select" required>@foreach($projects as $project)<option value="{{ $project->id }}" @selected((int) old('project_id', $task->project_id) === $project->id)>{{ $project->name }}</option>@endforeach</select></div><div class="col-md-6"><label class="form-label">Kolom</label><select name="stage_id" id="pm-stage" class="form-select">@foreach($projects as $project)@foreach($project->stages as $stage)<option data-project="{{ $project->id }}" value="{{ $stage->id }}" @selected((int) old('stage_id', $task->stage_id) === $stage->id)>{{ $project->name }} — {{ $stage->name }}</option>@endforeach @endforeach</select></div>
        <div class="col-md-6"><label class="form-label">Tanggal mulai</label><input type="date" name="start_date" value="{{ old('start_date', $task->start_date?->format('Y-m-d')) }}" class="form-control"></div><div class="col-md-6"><label class="form-label">Jatuh tempo</label><input type="date" name="due_date" value="{{ old('due_date', $task->due_date?->format('Y-m-d')) }}" class="form-control"></div>
        @php
            $selectedUsers = collect(old('assignees', $task->assignees->pluck('id')->all()))
                ->map(fn ($id) => (int) $id)
                ->all();
            $assigneeUsers = $projects->flatMap(fn ($projectOption) => $projectOption->members)
                ->unique('id')
                ->sortBy('name');
            $selectedProjectId = (string) old('project_id', $task->project_id);
        @endphp
        <div class="col-12"><label class="form-label" for="pm-assignees">Assignee ticket</label><select id="pm-assignees" name="assignees[]" class="form-select pm-select2" multiple data-placeholder="Pilih assignee dari member project">
            @foreach($assigneeUsers as $user)
                @php
                    $memberProjectIds = $projects
                        ->filter(fn ($projectOption) => $projectOption->members->contains('id', $user->id))
                        ->pluck('id')
                        ->map(fn ($id) => (string) $id)
                        ->all();
                @endphp
                <option data-projects="{{ implode(',', $memberProjectIds) }}" value="{{ $user->id }}" @selected(in_array((int) $user->id, $selectedUsers, true) && in_array($selectedProjectId, $memberProjectIds, true))>{{ $user->name }}{{ $user->jabatan ? ' — '.$user->jabatan : '' }}</option>
            @endforeach
        </select><div class="form-text">Pilihan assignee mengikuti member project yang dipilih.</div></div>
        <div class="col-12"><label class="form-label" for="pm-description-editor">Deskripsi</label>
            @include('pm.partials.rich-editor', [
                'fieldName' => 'description',
                'fieldId' => 'pm-description',
                'initialContent' => \App\Support\PmHtml::sanitize(old('description', $task->description)),
                'projectId' => old('project_id', $task->project_id),
                'taskId' => $task->exists ? $task->id : null,
            ])
            <div class="form-text">Format teks dengan toolbar, tambahkan gambar, tautan, atau lampiran file ke dalam deskripsi.</div>
            @error('description')<div class="text-danger small">{{ $message }}</div>@enderror
        </div></div>
        <div class="mt-4 d-flex gap-2"><button type="submit" class="btn btn-primary"><i class="bi bi-save me-1"></i>Simpan</button><a href="{{ $task->project_id ? route('pm.projects.board', $task->project_id) : route('pm.projects.index') }}" class="btn btn-outline-secondary">Batal</a></div>
    </form></div></div></div></div></div>
    <script>document.addEventListener('DOMContentLoaded',function(){const p=document.getElementById('pm-project'),s=document.getElementById('pm-stage');function f(){const id=p.value;Array.from(s.options).forEach(o=>{o.hidden=o.dataset.project!==id;if(!o.hidden&&!s.value)s.value=o.value;});if(s.selectedOptions[0]?.hidden){const first=Array.from(s.options).find(o=>!o.hidden);if(first)s.value=first.value;}}p.addEventListener('change',f);f();});</script>
</x-app-layout>
