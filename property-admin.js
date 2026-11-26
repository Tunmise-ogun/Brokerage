(function ($) {
  $(function () {
    var field = $('#bos-property-gallery-ids');
    var preview = $('#bos-property-gallery-preview');
    var frame;
    $('#bos-property-select-gallery').on('click', function (event) {
      event.preventDefault();
      if (frame) { frame.open(); return; }
      frame = wp.media({ title: 'Choose property photos', button: { text: 'Use photos' }, multiple: true, library: { type: 'image' } });
      frame.on('select', function () {
        var ids = [];
        preview.empty();
        frame.state().get('selection').each(function (attachment) {
          var image = attachment.toJSON();
          ids.push(image.id);
          var src = image.sizes && image.sizes.thumbnail ? image.sizes.thumbnail.url : image.url;
          $('<img>', { src: src, alt: '', width: 68, height: 68 }).appendTo(preview);
        });
        field.val(ids.join(','));
      });
      frame.open();
    });
    $('#bos-property-clear-gallery').on('click', function (event) {
      event.preventDefault();
      field.val('');
      preview.empty();
    });
  });
}(jQuery));
