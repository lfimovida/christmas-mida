using System.Globalization;

namespace LFImovida.Mobile.Core;

/// <summary>
/// Safe local names and types for files the page hands to the app. The page
/// chooses neither: an HTML or APK "download" must not reach the OS as such.
/// </summary>
public static class DownloadNames
{
    public const string FallbackType = "application/octet-stream";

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

    /// <summary>The page's type when it is one of ours, else <see cref="FallbackType"/>.</summary>
    public static string ContentType(string? contentType)
    {
        var type = (contentType ?? "").Split(';')[0].Trim().ToLowerInvariant();
        return Extensions.ContainsKey(type) ? type : FallbackType;
    }

    /// <summary>
    /// The page's suggested name, reduced to a plain file name: no directory
    /// parts, no control, format (e.g. right-to-left override) or reserved
    /// characters, no leading dots, at most 100 characters. The extension is
    /// the one of <see cref="ContentType"/>; with the fallback type only one of
    /// our known extensions survives.
    /// </summary>
    public static string Sanitize(string? suggested, string? contentType)
    {
        var name = (suggested ?? "").Replace('\\', '/');
        name = name[(name.LastIndexOf('/') + 1)..];

        var invalid = new HashSet<char>(Path.GetInvalidFileNameChars()) { ':', '*', '?', '"', '<', '>', '|' };
        name = new string(name.Where(c => !char.IsControl(c) && !invalid.Contains(c)
            && CharUnicodeInfo.GetUnicodeCategory(c) != UnicodeCategory.Format).ToArray()).Trim().TrimStart('.');

        var own = Path.GetExtension(name).ToLowerInvariant();
        var stem = own.Length is > 1 and <= 10 ? Path.GetFileNameWithoutExtension(name) : name;

        var type = ContentType(contentType);
        string ext;
        if (type != FallbackType)
            ext = own == ".jpeg" && type == "image/jpeg" ? own : Extensions[type];
        else
            ext = Extensions.ContainsValue(own) || own == ".jpeg" ? own : "";

        stem = stem.Trim();
        if (string.IsNullOrWhiteSpace(stem))
            stem = "documento";
        var max = 100 - ext.Length;
        if (stem.Length > max)
            stem = stem[..max];
        return stem + ext;
    }
}
