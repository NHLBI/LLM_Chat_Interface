'use strict';

function librarySelectorResolvePath(path) {
    if (typeof resolveAppPath === 'function') {
        return resolveAppPath(path);
    }
    return path;
}

function createChatForLibrarySelection() {
    return fetch(librarySelectorResolvePath('new_chat.php'), {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            'X-Requested-With': 'XMLHttpRequest'
        }
    })
        .then(function (response) {
            if (!response.ok) {
                throw new Error('Unable to create chat');
            }
            return response.json();
        })
        .then(function (json) {
            var newChatId = json && typeof json.chat_id === 'string' ? json.chat_id.trim() : '';
            if (!newChatId) {
                throw new Error('Invalid chat id response');
            }
            return newChatId;
        });
}

function closeLibraryModal() {
    var modal = document.getElementById('libraryModal');
    if (modal) {
        modal.style.display = 'none';
    }
}

function cancelLibraryModal() {
    closeLibraryModal();
}

function renderLibrarySelectorRows(libraries) {
    var list = document.getElementById('libraryList');
    if (!list) {
        return;
    }
    list.innerHTML = '';

    if (!Array.isArray(libraries) || !libraries.length) {
        var empty = document.createElement('p');
        empty.textContent = 'No libraries are available yet.';
        list.appendChild(empty);
        return;
    }

    libraries.forEach(function (lib) {
        var libId = parseInt(lib.id, 10);
        if (!Number.isFinite(libId) || libId <= 0) {
            return;
        }

        var row = document.createElement('div');
        row.className = 'library-picker-row';
        row.setAttribute('data-library-id', String(libId));

        var textWrap = document.createElement('div');
        textWrap.className = 'library-picker-meta';

        var name = document.createElement('div');
        name.className = 'library-picker-name';
        name.textContent = lib.name || ('Library ' + libId);
        textWrap.appendChild(name);

        var details = [];
        if (lib.description) {
            details.push(lib.description);
        }

        var meta = document.createElement('div');
        meta.className = 'library-picker-detail';
        meta.textContent = details.join(' | ');
        textWrap.appendChild(meta);

        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'library-picker-action';
        button.textContent = lib.selected ? 'Selected' : 'Select';
        button.disabled = !!lib.selected;
        button.addEventListener('click', function () {
            selectLibraryForCurrentChat(libId, button);
        });

        row.appendChild(textWrap);
        row.appendChild(button);
        list.appendChild(row);
    });
}

function selectLibraryForCurrentChat(libraryId, button) {
    if (button) {
        button.disabled = true;
    }
    var targetChatId = (typeof chatId === 'string' && chatId) ? chatId : '';
    var createdNewChat = false;

    var chatPromise = targetChatId ? Promise.resolve(targetChatId) : createChatForLibrarySelection();
    chatPromise
        .then(function (resolvedChatId) {
            targetChatId = resolvedChatId;
            if (typeof chatId === 'undefined' || !chatId) {
                createdNewChat = true;
                chatId = resolvedChatId;
            }

            return fetch(librarySelectorResolvePath('select_library.php'), {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                credentials: 'same-origin',
                body: JSON.stringify({
                    chat_id: targetChatId,
                    library_id: libraryId
                })
            });
        })
        .then(function (response) {
            if (!response.ok) {
                throw new Error('Unable to select library');
            }
            return response.json();
        })
        .then(function () {
            closeLibraryModal();
            if (createdNewChat) {
                window.location.href = '/' + application_path + '/' + encodeURIComponent(targetChatId);
                return;
            }
            if (typeof fetchAndUpdateChatTitles === 'function') {
                fetchAndUpdateChatTitles((typeof search_term !== 'undefined') ? search_term : '', false);
            }
        })
        .catch(function (err) {
            console.error('selectLibraryForCurrentChat error', err);
            alert('Unable to select this library. Please try again.');
            if (button) {
                button.disabled = false;
            }
        });
}

function openLibraryModal() {
    var modal = document.getElementById('libraryModal');
    var list = document.getElementById('libraryList');
    if (!modal || !list) {
        return;
    }

    list.innerHTML = '<p>Loading libraries...</p>';
    modal.style.display = 'flex';
    var query = (typeof chatId === 'string' && chatId) ? ('?chat_id=' + encodeURIComponent(chatId)) : '';

    fetch(librarySelectorResolvePath('get_libraries.php' + query), {
        method: 'GET',
        credentials: 'same-origin',
        headers: {
            'X-Requested-With': 'XMLHttpRequest'
        }
    })
        .then(function (response) {
            if (!response.ok) {
                throw new Error('Unable to load libraries');
            }
            return response.json();
        })
        .then(function (json) {
            renderLibrarySelectorRows(Array.isArray(json.libraries) ? json.libraries : []);
        })
        .catch(function (err) {
            console.error('openLibraryModal error', err);
            list.innerHTML = '<p>Unable to load libraries right now.</p>';
        });
}
