namespace LFImovida.Mobile.Core;

/// <summary>Safe local file names for files the page hands to the app.</summary>
public static class DownloadNames
{
    private static readonly Dictionary<string, string> Extensions = new(StringComparer.OrdinalIgnoreCase)
    {
        ["application/pdf"] = ".pdf",
        ["image/jpeg"] = ".jpg",
        ["image/png"] = ".png",
        ["image/webp"] = ".webp",
        ["text/csv"] = ".csv",
        ["application/zip"] = ".zip",
        ["application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"] = ".xlsx",
        ["application/vnd.openxmlformats-officedocument.wordprocessingml.document"] = ".docx",
    };

    /// <summary>
    /// The page's suggested name, reduced to a plain file name: no directory
    /// parts, no control or reserved characters, no leading dots, at most 100
    /// characters, and an extension matching the content type when it has none.
    /// </summary>
    public static string Sanitize(string? suggested, string? contentType)
    {
        var name = suggested ?? "";
        name = name.Replace('\\', '/');
        name = name[(name.LastIndexOf('/') + 1)..];

        var invalid = new HashSet<char>(Path.GetInvalidFileNameChars()) { ':', '*', '?', '"', '<', '>', '|' };
        name = new string(name.Where(c => !char.IsControl(c) && !invalid.Contains(c)).ToArray()).Trim().TrimStart('.');

        var ext = Path.GetExtension(name);
        if (ext.Length > 10)
            ext = "";
        if (string.IsNullOrEmpty(ext) && contentType is not null
            && Extensions.TryGetValue(contentType.Split(';')[0].Trim(), out var mapped))
            ext = mapped;

        var stem = Path.GetExtension(name).Length is > 0 and <= 10 ? Path.GetFileNameWithoutExtension(name) : name;
        if (string.IsNullOrWhiteSpace(stem))
            stem = "documento";

        var max = 100 - ext.Length;
        if (stem.Length > max)
            stem = stem[..max];
        return stem + ext;
    }
}
