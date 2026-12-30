<?php if ($exception['trace']) { ?>
<pre class="stacktrace">
<?php
    echo $this->escape($exception['class']).":\n";
    if ($exception['message']) {
        echo $this->escape($exception['message'])."\n";
    }

    $nextFrame = 0;
    foreach ($this->shortenTrace($exception['trace']) as $i => $trace) {
        if ($omittedFrames = $i - $nextFrame) {
            echo "\n  ... ".$omittedFrames.' frames omitted ...';
        }
        $nextFrame = $i + 1;
        echo "\n  ";
        if ($trace['function']) {
            echo $this->escape('at '.$trace['class'].$trace['type'].$trace['function']).'('.(isset($trace['args']) ? $this->formatArgsAsText($trace['args']) : '').')';
        }
        if ($trace['file'] && $trace['line']) {
            echo($trace['function'] ? "\n     (" : 'at ').strtr(strip_tags($this->formatFile($trace['file'], $trace['line'])), [' at line '.$trace['line'] => '']).':'.$trace['line'].($trace['function'] ? ')' : '');
        }
    }
?>
</pre>
<?php } ?>
