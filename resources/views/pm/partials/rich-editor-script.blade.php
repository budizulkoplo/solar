<script>
    document.querySelectorAll('.pm-rich-editor').forEach(function (container) {
        const input = document.getElementById(container.dataset.inputId);
        const surface = document.getElementById(container.dataset.editorId);
        const toolbar = container.querySelector('.pm-rich-toolbar');
        const quill = new Quill(surface, {
            theme: 'snow',
            modules: {
                toolbar: {
                    container: toolbar,
                    handlers: {
                        image: function () { upload('image'); },
                        attach: function () { upload('attachment'); },
                    },
                },
            },
        });

        if (input.value) quill.clipboard.dangerouslyPasteHTML(input.value);

        async function upload(kind) {
            const selection = quill.getSelection(true) || { index: Math.max(0, quill.getLength() - 1), length: 0 };
            const picker = document.createElement('input');
            picker.type = 'file';
            picker.accept = kind === 'image'
                ? 'image/jpeg,image/png,image/gif,image/webp,image/avif'
                : '.jpg,.jpeg,.png,.gif,.webp,.avif,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv,.zip,.rar,.7z,.mp3,.wav,.mp4,.mov';
            picker.onchange = async function () {
                if (!picker.files || !picker.files.length) return;

                const formData = new FormData();
                formData.append('upload', picker.files[0]);
                formData.append('kind', kind);
                if (container.dataset.taskId) {
                    formData.append('task_id', container.dataset.taskId);
                } else {
                    formData.append('project_id', container.dataset.projectId);
                }

                try {
                    const response = await fetch(container.dataset.uploadUrl, {
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                            'Accept': 'application/json',
                        },
                        body: formData,
                    });
                    const result = await response.json();
                    if (!response.ok) throw new Error(result.message || 'Gagal mengunggah file.');

                    quill.deleteText(selection.index, selection.length, 'user');
                    if (kind === 'image') {
                        quill.insertEmbed(selection.index, 'image', result.url, 'user');
                        quill.setSelection(selection.index + 1, 0, 'silent');
                    } else {
                        const name = result.name || picker.files[0].name;
                        quill.insertText(selection.index, name, { link: result.url }, 'user');
                        quill.setSelection(selection.index + name.length, 0, 'silent');
                    }
                } catch (error) {
                    alert(error.message || 'Gagal mengunggah file.');
                }
            };
            picker.click();
        }

        const form = container.closest('form');
        if (form) {
            form.addEventListener('submit', function (event) {
                const html = quill.root.innerHTML;
                input.value = html === '<p><br></p>' ? '' : html;

                if (container.dataset.required === 'true'
                    && !quill.getText().trim()
                    && !quill.root.querySelector('img')) {
                    event.preventDefault();
                    alert('Tulis komentar atau lampirkan file terlebih dahulu.');
                    quill.focus();
                }
            });
        }
    });
</script>
