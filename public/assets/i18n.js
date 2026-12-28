// Shared by the gallery, sign-in flow and settings trays.
(function () {
    'use strict';
    var dictionary = document.getElementById('translations');
    var messages = dictionary ? JSON.parse(dictionary.textContent) : {};
    window.marqueeText = function (text) {
        var key = text.trim();
        return Object.prototype.hasOwnProperty.call(messages, key) ? text.replace(key, messages[key]) : text;
    };
})();
