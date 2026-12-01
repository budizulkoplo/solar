<div class="pm-rich-editor" data-input-id="{{ $fieldId }}" data-editor-id="{{ $fieldId }}-editor"
     data-upload-url="{{ route('pm.tasks.editor.upload') }}" data-project-id="{{ $projectId ?? '' }}"
     data-task-id="{{ $taskId ?? '' }}" data-required="{{ !empty($required) ? 'true' : 'false' }}">
    <textarea name="{{ $fieldName }}" id="{{ $fieldId }}" hidden>{{ $initialContent }}</textarea>
    <div class="pm-rich-toolbar">
        <span class="ql-formats">
            <select class="ql-header">
                <option selected></option>
                <option value="1"></option>
                <option value="2"></option>
                <option value="3"></option>
            </select>
            <select class="ql-font"></select>
            <select class="ql-size">
                <option value="small"></option>
                <option selected></option>
                <option value="large"></option>
                <option value="huge"></option>
            </select>
        </span>
        <span class="ql-formats">
            <button type="button" class="ql-bold"></button>
            <button type="button" class="ql-italic"></button>
            <button type="button" class="ql-underline"></button>
            <button type="button" class="ql-strike"></button>
        </span>
        <span class="ql-formats">
            <select class="ql-color"></select>
            <select class="ql-background"></select>
        </span>
        <span class="ql-formats">
            <button type="button" class="ql-list" value="ordered"></button>
            <button type="button" class="ql-list" value="bullet"></button>
            <button type="button" class="ql-indent" value="-1"></button>
            <button type="button" class="ql-indent" value="+1"></button>
        </span>
        <span class="ql-formats">
            <select class="ql-align"></select>
            <button type="button" class="ql-blockquote"></button>
            <button type="button" class="ql-code-block"></button>
        </span>
        <span class="ql-formats">
            <button type="button" class="ql-link"></button>
            <button type="button" class="ql-image"></button>
            <button type="button" class="ql-attach" aria-label="Lampirkan file" title="Lampirkan file">
                <i class="bi bi-paperclip"></i>
            </button>
            <button type="button" class="ql-clean"></button>
        </span>
    </div>
    <div id="{{ $fieldId }}-editor" class="pm-rich-surface"></div>
</div>
