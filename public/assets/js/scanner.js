/**
 * BizlqScanner - thin wrapper around the vendored ZXing barcode-decoding engine.
 * Every ZXing-specific detail (format list, decode hints, engine internals) lives only in this
 * file, so a future format addition or engine swap never touches the pages that call it.
 */
window.BizlqScanner = (function () {
  'use strict';

  var reader = null;

  function defaultFormats() {
    if (!window.ZXing) return [];
    var F = window.ZXing.BarcodeFormat;
    return [F.EAN_13, F.EAN_8, F.UPC_A, F.UPC_E, F.CODE_128, F.CODE_39, F.QR_CODE];
  }

  function supported() {
    return !!(window.ZXing && navigator.mediaDevices && navigator.mediaDevices.getUserMedia);
  }

  /**
   * Starts decoding from the device camera into videoEl. Calls onDetect(text) once per
   * successful decode (the caller decides whether to stop() or keep scanning). Calls
   * onError(reason) on failure ('unsupported' | 'permission_denied' | 'start_failed').
   */
  function start(videoEl, onDetect, onError, formats) {
    if (!supported()) { if (onError) onError('unsupported'); return; }
    try {
      var hints = new Map();
      hints.set(window.ZXing.DecodeHintType.POSSIBLE_FORMATS, formats || defaultFormats());
      reader = new window.ZXing.BrowserMultiFormatReader(hints);
      reader.decodeFromConstraints(
        { video: { facingMode: 'environment' } },
        videoEl,
        function (result) { if (result) onDetect(result.getText()); }
      ).catch(function (e) {
        if (onError) onError(e && e.name === 'NotAllowedError' ? 'permission_denied' : 'start_failed');
      });
    } catch (e) {
      if (onError) onError('start_failed');
    }
  }

  function stop() {
    if (reader) {
      try { reader.reset(); } catch (e) { /* already stopped */ }
      reader = null;
    }
  }

  return { supported: supported, start: start, stop: stop, defaultFormats: defaultFormats };
})();
